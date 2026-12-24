<?php

declare(strict_types=1);

namespace Kumwe\Producer\Render;

use Kumwe\Producer\Css\BaseStylesheet;
use Kumwe\Producer\Css\ScopedStylesheet;

/**
 * The composition renderer of the semantic web profile.
 *
 * Walks a Blueprint's roots depth-first, wraps every node in its scoped,
 * attributed block element, resolves the node's renderer through the
 * registry, and assembles the page's HTML, its static CSS, and the requested
 * enhancements — a faithful PHP port of renderer-web's renderer.ts.
 * Rendering assembles bounded, escaped markup from data; it never evaluates
 * stored markup, styles, or scripts, and it never emits a script or style
 * element. Deterministic: identical input renders identical bytes.
 *
 * @since   0.1.0
 */
final class CompositionRenderer
{
    /**
     * The block type to renderer mapping consulted for every node.
     *
     * @since   0.1.0
     */
    private readonly BlockRendererRegistry $registry;

    /**
     * @param   ?BlockRendererRegistry  $registry  The exact registrations
     *     and draft implementations to consult; null means the complete
     *     non-authoritative core draft catalog.
     * @since   0.1.0
     */
    public function __construct(?BlockRendererRegistry $registry = null)
    {
        $this->registry = $registry ?? BlockRendererRegistry::withCoreCatalog();
    }

    /**
     * Render a list of Blueprint root nodes into the page's HTML, its
     * static CSS (the base stylesheet followed by every non-empty per-node
     * scoped sheet, in encounter order, concatenated byte-exactly), and the
     * enhancement requests in document order.
     *
     * @param   list<\stdClass>  $roots    Decoded Blueprint nodes.
     * @param   ?RenderContext   $context  Host rendering authority; null
     *     means no binding resolver, no media resolver, no blob authority,
     *     and no scoped styles — every dependent block falls back closed.
     * @return  RenderResult  The immutable rendering outcome.
     * @throws  RenderException  When a node is not a decoded object or
     *     carries a node id outside the schema-valid identifier grammar.
     * @since   0.1.0
     */
    public function render(array $roots, ?RenderContext $context = null): RenderResult
    {
        return $this->renderWithCoordinates($roots, $context ?? new RenderContext(), []);
    }

    /**
     * Render roots against a preflighted dependency-lock index.
     *
     * Strict published policy first proves every lock has one trusted exact
     * registration. Draft policy may use the sole registered revision for
     * a type/version and retains renderer-web's bounded fallback.
     *
     * @param   list<\stdClass>                     $roots        Blueprint roots.
     * @param   RenderContext                       $context      Host authority.
     * @param   array<string, BlockCoordinate|null> $coordinates Exact locks;
     *                                                          null is ambiguous.
     * @param   ?\stdClass  $pageTypography  Optional document text defaults.
     *
     * @return  RenderResult  Immutable rendering outcome.
     *
     * @throws  RenderException  When strict lock proof or rendering fails.
     *
     * @since   0.2.0
     */
    private function renderWithCoordinates(
        array $roots,
        RenderContext $context,
        array $coordinates,
        ?\stdClass $pageTypography = null,
    ): RenderResult {
        if ($context->policy === RenderPolicy::RequireRegistered) {
            foreach ($coordinates as $coordinate) {
                if (!$coordinate instanceof BlockCoordinate || !$this->registry->supports($coordinate)) {
                    throw new RenderException('A published block dependency lock is ambiguous or unavailable.');
                }
            }
        }
        $state = new RenderState($context, $this, $coordinates, $pageTypography);
        $html = $this->renderNodes($roots, $state);
        if (
            $state->context->previewMarkerMap !== null
            && count($state->previewMarkers) !== count($state->context->previewMarkerMap)
        ) {
            throw new RenderException('The preview marker inventory does not match the rendered tree.');
        }
        $parts = [BaseStylesheet::css($context->visualStyles), ...$state->css];
        $css = implode('', array_values(array_filter($parts, static fn (string $part): bool => $part !== '')));

        return new RenderResult($html, $css, $state->enhancements);
    }

    /**
     * Render a decoded Blueprint document (an object carrying `roots`),
     * with the same guarantees as {@see self::render()}.
     *
     * @param   \stdClass       $document  The decoded Blueprint document.
     * @param   ?RenderContext  $context   Host rendering authority; null
     *     fails closed exactly as in {@see self::render()}.
     * @return  RenderResult  The immutable rendering outcome.
     * @throws  RenderException  When the document carries no roots list, or
     *     rendering the roots refuses as in {@see self::render()}.
     * @since   0.1.0
     */
    public function renderDocument(\stdClass $document, ?RenderContext $context = null): RenderResult
    {
        $roots = $document->roots ?? null;
        if (!is_array($roots) || !array_is_list($roots)) {
            throw new RenderException('A Blueprint document must carry a roots list.');
        }
        $rootNodes = [];
        foreach ($roots as $root) {
            if (!$root instanceof \stdClass) {
                throw new RenderException('Blueprint nodes must be decoded objects.');
            }
            $rootNodes[] = $root;
        }

        return $this->renderWithCoordinates(
            $rootNodes,
            $context ?? new RenderContext(),
            self::blockCoordinates($document),
            ($document->typography ?? null) instanceof \stdClass ? $document->typography : null,
        );
    }

    /**
     * Render a node list into concatenated block markup, accumulating CSS
     * and enhancements on the shared state.
     *
     * @internal engine plumbing for {@see RenderState}
     *
     * @param   list<\stdClass>  $nodes  Decoded Blueprint nodes.
     * @param   RenderState      $state  The per-render accumulation.
     * @return  string  The nodes' escaped markup, in document order.
     * @throws  RenderException  When a node is not a decoded object or its
     *     id fails {@see self::scopeFor()}.
     * @since   0.1.0
     */
    public function renderNodes(array $nodes, RenderState $state): string
    {
        $html = '';
        foreach ($nodes as $node) {
            if (!$node instanceof \stdClass) {
                throw new RenderException('Blueprint nodes must be decoded objects.');
            }
            $html .= $this->renderNode($node, $state);
        }

        return $html;
    }

    /**
     * Render one node: compile any host scoped-style intent registered for
     * its id, then wrap the type-specific content in the scoped wrapper
     * element carrying the block, node, scope, and presentation data
     * attributes — every attribute value escaped. Description items and
     * navigation items get their reference wrapper shapes; every other
     * type wraps in a div.
     *
     * @param   \stdClass    $node   The decoded Blueprint node.
     * @param   RenderState  $state  The per-render accumulation.
     * @return  string  The node's complete escaped block markup.
     * @throws  RenderException  When the node id fails
     *     {@see self::scopeFor()} or its scoped-style intent is refused.
     * @since   0.1.0
     */
    private function renderNode(\stdClass $node, RenderState $state): string
    {
        $id = Properties::stringValue($node->id ?? null);
        $scope = self::scopeFor($id);
        if (array_key_exists($id, $state->context->scopedStyles)) {
            $sheet = $state->context->scopedStyles[$id];
            if (is_object($sheet) || is_array($sheet)) {
                $state->css[] = ScopedStylesheet::compile($scope, $sheet);
            }
        }
        $type = Properties::stringValue($node->type ?? null);
        if ($state->context->visualStyles) {
            $site = $state->context->siteStyle;
            $state->css[] = self::blockStyles($node, $scope, $type, $site);
            // Hosts can supply their own inner markup for the same locked Columns type.
            // The scoped track plan belongs to the node, independent of its block renderer.
            if ($type === BlockTypes::COLUMNS && property_exists($node, 'tracks')) {
                $responsive = $node->responsive ?? null;
                $columns = $responsive instanceof \stdClass ? ($responsive->columns ?? null) : null;
                $base = Properties::integerProperty(Properties::property($node, 'columns'), 1, 12, 1);
                $counts = [];
                $count = $base;
                foreach (['compact', 'medium', 'expanded'] as $view) {
                    $override = $columns instanceof \stdClass ? ($columns->{$view} ?? null) : null;
                    $count = Properties::integerProperty($override, 1, 12, $count);
                    $counts[$view] = $count;
                }
                $state->css[] = self::trackCss($node->tracks, $scope, $counts, count($state->slotNodes($node, 'items')));
            }
            $level = match ($type) {
                BlockTypes::HEADING => 'h' . Properties::integerProperty(Properties::property($node, 'level'), 1, 6, 2),
                BlockTypes::ARTICLE => 'h2',
                default => 'h3',
            };
            $styles = $state->textStylesFor($node->typography ?? null, $level);
            $state->css[] = self::typographyCss($styles, $scope, $type, $level, $site);
        }
        $presentation = $this->presentationAttributes($node, $scope, $state);
        if ($state->context->visualStyles && $type === BlockTypes::CARD) {
            $appearance = Properties::enumProperty(Properties::property($node, 'appearance'), ['bordered', 'elevated'], '');
            if ($appearance !== '') {
                $presentation .= ' data-studio-card="' . $appearance . '"';
            }
        }
        $content = $this->renderType($node, $type, $scope, $state);
        $previewMarker = '';
        if ($state->context->previewMarkerMap !== null) {
            $marker = $state->context->previewMarkerFor($id);
            if ($marker === null || isset($state->previewMarkers[$marker])) {
                throw new RenderException('The preview marker inventory does not identify each node exactly once.');
            }
            $state->previewMarkers[$marker] = true;
            $previewMarker = ' data-studio-preview-marker="' . SafeMarkup::escapeAttribute($marker) . '"';
        }
        $attributes = 'data-studio-block="' . SafeMarkup::escapeAttribute(self::blockName($type)) . '"'
            . ' data-studio-node="' . SafeMarkup::escapeAttribute($id) . '"'
            . ' data-studio-scope="' . $scope . '"' . $previewMarker . $presentation;
        $hidden = $state->isNodeHidden($id) ? ' hidden' : '';
        if ($type === BlockTypes::DESCRIPTION_ITEM) {
            return '<div data-studio-description-item ' . $attributes . $hidden . '>' . $content . '</div>';
        }
        if ($type === BlockTypes::NAVIGATION_ITEM) {
            return '<li data-studio-navigation-item ' . $attributes . $hidden . '>' . $content . '</li>';
        }

        return '<div ' . $attributes . $hidden . '>' . $content . '</div>';
    }

    /**
     * Size direct children only. A narrower view with a different column
     * count needs its own equal grid, independent of the desktop ratio.
     *
     * @param   mixed  $tracks  Per-viewport widths in shares or negative fixed pixels.
     * @param   string  $scope  Scope of this row.
     * @param   array<string, int>  $counts  Active track counts.
     * @param   int  $children  Number of cells, including those in wrapped rows.
     * @return  string  Closed, scoped grid and optional ordering rules.
     * @throws  RenderException  For an invalid column plan.
     * @since   0.13.0
     */
    private static function trackCss(mixed $tracks, string $scope, array $counts, int $children): string
    {
        if (!$tracks instanceof \stdClass || (array) $tracks === [] || array_diff_key((array) $tracks, $counts) !== []) {
            throw new RenderException('Invalid column viewports.');
        }
        $reverse = false;
        $plans = [];
        foreach (get_object_vars($tracks) as $view => $plan) {
            if (
                !$plan instanceof \stdClass
                || array_diff(array_keys((array) $plan), ['widths', 'reverse']) !== []
                || (property_exists($plan, 'reverse') && !is_bool($plan->reverse))
                || !isset($plan->widths) || !is_array($plan->widths) || !array_is_list($plan->widths)
                || $plan->widths === [] || count($plan->widths) > 12
            ) {
                throw new RenderException('Invalid column plan.');
            }
            $widths = [];
            foreach ($plan->widths as $candidate) {
                $width = Properties::integerProperty($candidate, -960, 100, 0);
                if ($width > -64 && $width < 1) {
                    throw new RenderException('Invalid column width.');
                }
                $widths[] = $width;
            }
            $plans[$view] = ['widths' => $widths, 'reverse' => ($plan->reverse ?? false) === true];
            $reverse = $reverse || $plans[$view]['reverse'];
        }
        $selector = '[data-studio-scope=' . $scope . ']>[data-studio-layout=columns]';
        $previous = '';
        $css = '';
        foreach ($counts as $view => $count) {
            $widths = $plans[$view]['widths'] ?? [];
            $fixedCount = count(array_filter($widths, static fn (int $width): bool => $width < 0));
            $sizes = [];
            foreach (count($widths) === $count ? $widths : array_fill(0, $count, 1) as $width) {
                $sizes[] = $width > 0
                    ? 'minmax(0,' . $width . 'fr)'
                    : 'min(' . -$width . 'px,' . intdiv(80, $fixedCount) . '%)';
            }
            $rule = $selector . '{grid-template-columns:' . implode(' ', $sizes) . '}';
            if ($reverse) {
                for ($i = 1; $i <= $children; $i++) {
                    $order = ($plans[$view]['reverse'] ?? false) ? -$i : 0;
                    $rule .= $selector . '>:nth-child(' . $i . '){order:' . $order . '}';
                }
            }
            if ($rule !== $previous) {
                $css .= $view === 'compact' ? $rule : '@media (width>=' . ($view === 'medium' ? 48 : 75) . 'rem){' . $rule . '}';
            }
            $previous = $rule;
        }

        return $css;
    }

    /**
     * Resolve per-viewport block settings against the base property map.
     * Emit changed rules only, including any return to the base choices.
     *
     * @param   \stdClass  $node   Decoded node.
     * @param   string     $scope  CSS-safe scope generated from the node id.
     * @param   string     $type   Full block type.
     * @param   ?\stdClass  $site  Website defaults.
     * @return  string  Scoped rules in compact, medium and expanded order.
     * @since   0.10.0
     */
    private static function blockStyles(\stdClass $node, string $scope, string $type, ?\stdClass $site): string
    {
        $root = '[data-studio-scope=' . $scope . '][data-studio-block][data-studio-node]';

        return Properties::responsiveStyles(
            $node,
            static fn (callable $read, callable $has): string => self::viewportStyles($type, $root, $read, $has, $site),
        );
    }

    /**
     * Convert the closed block vocabulary to trusted CSS for one viewport.
     *
     * @param   string                  $type  Full block type.
     * @param   string                  $root  Scoped block selector.
     * @param   callable(string):mixed  $read  Read the effective property.
     * @param   callable(string):bool   $has   Whether a property is present.
     * @param   ?\stdClass              $site  Website defaults.
     * @return  string  The scoped rule or an empty string.
     * @since   0.10.0
     */
    private static function viewportStyles(
        string $type,
        string $root,
        callable $read,
        callable $has,
        ?\stdClass $site,
    ): string {
        $appearance = $read('appearance');
        $hues = [
            'error' => '#b42318',
            'danger' => '#b42318',
            'success' => '#11754b',
            'warning' => '#965400',
            'information' => '#1554b8',
            'comment' => '#6845aa',
            'neutral' => '#475569',
        ];
        $toneId = Properties::enumProperty($read('tone'), array_keys($hues), 'neutral');
        $hue = $hues[$toneId];

        switch ($type) {
            case BlockTypes::SECTION:
            case BlockTypes::STACK:
            case BlockTypes::COLUMNS:
            case BlockTypes::GRID:
                $parts = [];
                $spacing = Properties::integerProperty($site->spacing ?? null, 0, 128, -1);
                if ($type === BlockTypes::SECTION && ($has('alignment') || $has('spacing') || $spacing >= 0)) {
                    $parts[] = 'display:grid';
                }
                if ($read('spacing') === null && $spacing >= 0) {
                    $parts[] = 'gap:' . $spacing . 'px';
                } elseif ($has('spacing')) {
                    $parts[] = 'gap:' . match ($read('spacing')) {
                        'none' => '0',
                        'compact' => '.5rem',
                        'spacious' => '2rem',
                        default => '1rem',
                    };
                }
                if ($has('alignment')) {
                    $align = Properties::enumProperty($read('alignment'), ['start', 'center', 'end'], 'stretch');
                    $parts[] = 'align-items:' . $align;
                    if ($type === BlockTypes::SECTION) {
                        $parts[] = 'justify-items:' . $align;
                    }
                }
                if ($type === BlockTypes::STACK && $has('direction')) {
                    $parts[] = 'flex-direction:' . ($read('direction') === 'inline' ? 'row' : 'column');
                }
                if ($has('visibility')) {
                    $parts[] = 'visibility:' . ($read('visibility') === 'hidden' ? 'hidden' : 'visible');
                }

                return $parts === [] ? '' : $root . '>[data-studio-layout]{' . implode(';', $parts) . '}';
            case BlockTypes::CARD:
                $surface = match ($appearance) {
                    'bordered' => 'border:var(--studio-card-border,1px solid #8995a6);'
                        . 'background:var(--studio-card-bordered,transparent);box-shadow:none',
                    'elevated' => 'border:0;background:var(--studio-card-elevated,color-mix(in srgb,currentColor 6%,transparent));'
                        . 'box-shadow:var(--studio-card-shadow,0 .5rem 1.5rem #0004,0 0 0 1px #8883)',
                    default => 'border:0;background:transparent;box-shadow:none',
                };
                $padding = $appearance === 'bordered' || $appearance === 'elevated' ? 'var(--studio-card-padding,1rem)' : '0';

                $card = ($site !== null && ($site->card ?? null) instanceof \stdClass) ? $site->card : null;
                $inset = Properties::integerProperty($card->padding ?? null, 0, 128, -1);
                $align = Properties::enumProperty($card->align ?? null, ['start', 'center', 'end'], '');
                $color = Properties::siteColor($card->color ?? null);
                $theme = Properties::surfaceDeclarations($card, true);
                $text = $root . '>article>[data-studio-part=content] :where(p,li,th,td,blockquote)';

                return $root . '{border-radius:.75rem;' . $surface . '}'
                    . $root . ':not([data-studio-padding]){padding:' . ($inset >= 0 ? $inset . 'px' : $padding) . '}'
                    . ($theme !== '' ? $root . '{' . $theme . '}' : '')
                    . ($align !== '' ? $root . ':not([data-studio-align]){text-align:' . $align . '}' : '')
                    . ($color !== '' ? $text . '{color:' . $color . '}' : '')
                    . $root . '[data-studio-inverse=true]{background:var(--studio-inverse-background,CanvasText)}';
            case BlockTypes::CALL_TO_ACTION:
                $action = $appearance === 'link'
                    ? 'background:none;border:0;padding:0;color:inherit;text-decoration:underline'
                    : 'border-radius:.45em;border:1px solid;padding:.65em 1.15em;'
                        . ($appearance === 'secondary'
                            ? 'background:transparent;color:inherit'
                            : 'background:var(--studio-action-background,#2453bd);color:var(--studio-action-color,#fff);border-color:transparent');

                $target = $root . '>:is(a,span)[data-studio-part=action]:only-child';
                $button = ($site !== null && ($site->button ?? null) instanceof \stdClass) ? $site->button : null;
                $theme = Properties::surfaceDeclarations($button);
                $align = Properties::enumProperty($button->align ?? null, ['start', 'center', 'end'], '');
                if ($appearance === 'link') {
                    $link = Properties::siteColor($site->link ?? null);
                    $theme = $link === '' ? '' : 'color:' . $link;
                    $align = '';
                }

                return $target . '{display:inline-block;' . $action . '}'
                    . ($theme !== '' ? $target . '{' . $theme . '}' : '')
                    . ($align !== '' ? $root . ':not([data-studio-align]){text-align:' . $align . '}' : '');
            case BlockTypes::BADGE:
            case BlockTypes::LABEL:
                $ink = 'var(--studio-badge-' . $toneId . ',' . $hue . ')';
                $fill = match (true) {
                    $type === BlockTypes::LABEL => 'background:color-mix(in srgb,' . $hue
                        . ' 15%,transparent);color:inherit;border:0;border-inline-start:.2em solid ' . $hue,
                    $appearance === 'soft' => 'background:color-mix(in srgb,' . $ink
                        . ' 15%,transparent);color:' . $ink . ';border:0;border-inline-start:.2em solid ' . $ink,
                    $appearance === 'outline' => 'background:transparent;color:' . $ink . ';border:1px solid ' . $ink,
                    default => 'background:' . $hue . ';color:white;border:0',
                };

                return $root . '>span{padding:.2em .6em;opacity:1;' . $fill . '}';
            case BlockTypes::CALLOUT:
            case BlockTypes::NOTICE:
                return $root . '>aside{border-inline-start:.25rem solid ' . $hue
                    . ';padding:.75rem 1rem;background:color-mix(in srgb,' . $hue . ' 10%,transparent)}';
            case BlockTypes::DIVIDER:
                $style = Properties::enumProperty($read('style'), ['dotted', 'dashed'], 'solid');

                return $root . '>hr{border:0;border-block-start:2px ' . $style . '}';
            case BlockTypes::SPINNER:
                $size = match ($read('size')) {
                    'small' => '.75em',
                    'large' => '1.5em',
                    default => '1em',
                };

                return $root . ' [data-studio-spinner]{font-size:' . $size . '}';
            case BlockTypes::COVER:
                $align = Properties::enumProperty($read('alignment'), ['start', 'end'], 'center');

                return $root . '>[data-studio-cover]>[data-studio-part=content]{justify-self:' . $align . '}';
            case BlockTypes::GALLERY:
                return $root . '>[data-studio-gallery=grid]{display:block}'
                    . $root . '>[data-studio-gallery=grid]>div{display:grid;grid-template-columns:repeat(var(--studio-gallery-columns),minmax(0,1fr));gap:1rem}'
                    . $root . '>[data-studio-gallery=slideshow] figure{flex:0 0 100%}';
            case BlockTypes::DIAGRAM:
                $colors = match ($read('theme')) {
                    'dark' => 'background:#192337;color:#f6f7fa',
                    'forest' => 'background:#daf2df;color:#113e29',
                    default => 'background:#f2f4f7;color:#162130',
                };

                return $root . '>:is(pre,svg){box-sizing:border-box;max-width:100%;overflow:auto;padding:1rem;' . $colors . '}';
            case BlockTypes::EMBED:
                $ratio = match ($read('aspect-ratio')) {
                    '1:1' => '1',
                    '4:3' => '4/3',
                    '21:9' => '21/9',
                    default => '16/9',
                };

                return $root . '{aspect-ratio:' . $ratio . ';overflow:auto;display:grid;place-items:center;border:1px solid}';
            case BlockTypes::MATH:
                $mode = $read('display-mode') === false ? 'display:inline;text-align:start' : 'display:block;text-align:center';

                return $root . '>[data-studio-math-source]{' . $mode . '}';
            default:
                return '';
        }
    }

    /**
     * Match only the owning block's semantic text parts.
     *
     * @param   array<string, array{css: string, decoration: string}>  $styles  Declarations by part.
     * @param   string  $scope  CSS-safe scope generated from the node id.
     * @param   string  $type   The full block type.
     * @param   string  $headingLevel  Semantic title level.
     * @param   ?\stdClass  $site  Website defaults.
     * @return  string  Scoped rules in renderer-web display order.
     * @since   0.10.0
     */
    private static function typographyCss(
        array $styles,
        string $scope,
        string $type,
        string $headingLevel,
        ?\stdClass $site,
    ): string {
        if ($styles === []) {
            return '';
        }
        $heading = '[data-studio-part=heading]';
        $content = '[data-studio-part=content]';
        $selectors = match ($type) {
            BlockTypes::HEADING => ['heading' => $heading],
            BlockTypes::RICH_TEXT => ['body' => $content],
            BlockTypes::CARD => ['heading' => 'article>' . $heading, 'body' => 'article>' . $content],
            BlockTypes::NOTICE, BlockTypes::CALLOUT => ['heading' => 'aside>' . $heading, 'body' => 'aside>' . $content],
            BlockTypes::ARTICLE => ['heading' => 'article>' . $heading],
            BlockTypes::ACCORDION_ITEM => ['heading' => 'details>summary'],
            BlockTypes::TAB => ['heading' => 'section>' . $heading],
            BlockTypes::CALL_TO_ACTION, BlockTypes::ATTACHMENT => ['body' => ':is(a,span)[data-studio-part=action]:only-child'],
            BlockTypes::BADGE => ['body' => '[data-studio-badge]'],
            BlockTypes::LABEL => ['body' => '[data-studio-label]'],
            default => [],
        };
        $css = '';
        foreach ($styles as $part => $declarations) {
            if (!isset($selectors[$part])) {
                continue;
            }
            $target = '[data-studio-scope=' . $scope . '][data-studio-block][data-studio-node]>' . $selectors[$part];
            $rich = str_ends_with($selectors[$part], $content);
            $css .= $target;
            if ($rich) {
                $css .= ',' . $target . ' *:is(p,li,h1,h2,h3,h4,h5,h6,blockquote,td,th)';
            }
            $css .= '{' . $declarations['css'] . '}';
            if ($declarations['decoration'] === '') {
                continue;
            }
            $level = $part === 'body' ? 'body' : $headingLevel;
            $group = $site->typography->{$level} ?? null;
            $reset = false;
            // Embedded rich text headings can inherit their own ornaments.
            foreach ($rich ? ['body', 'h1', 'h2', 'h3', 'h4', 'h5', 'h6'] : [$level] as $name) {
                $settings = $site->typography->{$name} ?? null;
                $role = $settings instanceof \stdClass ? ($settings->default ?? null) : null;
                $default = $role instanceof \stdClass ? ($role->decoration ?? null) : null;
                if (in_array($default, ['line', 'bullet'], true)) {
                    $reset = true;
                    break;
                }
            }
            $text = $rich
                ? ':is(' . $target . ':not(:has(*)):not(:empty),' . $target . ' :is(p,h1,h2,h3,h4,h5,h6,li:not(:has(p))))'
                : $target;
            $css .= self::ornaments($text, $declarations['decoration'], $group, $reset);
        }

        return $css;
    }

    /**
     * Draw line and bullet ornaments on semantic text only. Reset a host
     * pseudo-element only when replacing a Studio website ornament.
     *
     * @param   string  $target      Renderer-owned text selector.
     * @param   string  $decoration  Effective decoration.
     * @param   mixed   $group       Site text style for this level.
     * @param   bool    $reset       Whether Studio added an inherited ornament.
     * @return  string  Scoped rules.
     * @since   0.11.0
     */
    private static function ornaments(string $target, string $decoration, mixed $group, bool $reset): string
    {
        $group = $group instanceof \stdClass ? $group : null;
        $color = Properties::siteColor($group->ruleColor ?? null) ?: 'currentColor';
        $gap = Properties::integerProperty($group->ruleGap ?? null, 0, 100, 12);
        $length = Properties::integerProperty($group->ruleLength ?? null, 1, 100, 100);
        $width = Properties::integerProperty($group->ruleWidth ?? null, 1, 16, 2);
        $base = 'content:"";display:inline-block;vertical-align:middle;background:' . $color;
        if ($decoration === 'line') {
            $rule = $base . ';position:relative;inline-size:' . $length . '%;block-size:' . $width . 'px';

            return $target . '{overflow:clip}' . $target . '::before{' . $rule
                . ';margin-inline:-' . $length . '% 0;inset-inline-end:' . $gap . 'px}'
                . $target . '::after{' . $rule . ';margin-inline-end:-' . $length . '%;inset-inline-start:' . $gap . 'px}';
        }
        if ($decoration === 'bullet') {
            return $target . '::before{' . $base . ';position:static;inline-size:' . $width
                . 'px;block-size:' . ($length / 100) . 'em;margin-inline:0 ' . $gap . 'px}'
                . ($reset ? $target . '::after{content:none}' : '');
        }

        return $reset ? $target . '::before,' . $target . '::after{content:none}' : '';
    }

    /**
     * Emit only typed values. The motion runtime never consumes authored CSS
     * or expressions, including when rendering a partially edited draft.
     *
     * @param   mixed  $value  Per-block settings.
     * @param   mixed  $site   Default website motion.
     * @return  string  Bounded motion JSON before HTML attribute escaping.
     * @throws  RenderException  For an invalid or ambiguous scroll effect.
     * @since   0.13.0
     */
    private static function scrollSettings(mixed $value, mixed $site): string
    {
        $local = self::motionParameters($value);
        $defaults = self::motionParameters($site ?? new \stdClass());
        $json = json_encode((object) array_replace($defaults, $local));
        if ($json === false) {
            throw new RenderException('Cannot encode scroll settings.');
        }

        return $json;
    }

    /**
     * @param   mixed  $data  A motion record.
     * @return  array<string, mixed>  Canonically ordered parameters.
     * @throws  RenderException  For malformed motion values.
     * @since   0.13.0
     */
    private static function motionParameters(mixed $data): array
    {
        $ranges = ['delay' => [0, 5000], 'distance' => [1, 150], 'duration' => [100, 5000]];
        $options = [
            'direction' => ['down', 'left', 'right', 'up'],
            'easing' => ['linear', 'ease', 'ease-in', 'ease-out', 'ease-in-out'],
        ];
        if (!$data instanceof \stdClass || array_diff_key((array) $data, $ranges, $options, ['parallax' => true]) !== []) {
            throw new RenderException('Invalid motion parameters.');
        }
        $result = [];
        foreach (['delay', 'direction', 'distance', 'duration', 'easing'] as $key) {
            if (!property_exists($data, $key)) {
                continue;
            }
            if (isset($ranges[$key])) {
                $result[$key] = self::bounded($data->{$key}, ...$ranges[$key]);
            } elseif (isset($options[$key]) && in_array($data->{$key}, $options[$key], true)) {
                $result[$key] = $data->{$key};
            } else {
                throw new RenderException('Invalid motion parameter.');
            }
        }
        if (property_exists($data, 'parallax')) {
            $result['parallax'] = self::scrollEffects($data->parallax);
        }

        return $result;
    }

    /**
     * @param  mixed  $value  Candidate integer.
     * @param  int    $min    Lowest accepted value.
     * @param  int    $max    Highest accepted value.
     * @return  int  An exact, in-range setting.
     * @throws  RenderException  If the value is outside its range.
     * @since   0.13.0
     */
    private static function bounded(mixed $value, int $min, int $max): int
    {
        $number = Properties::integerProperty($value, $min, $max, $min - 1);
        if ($number < $min) {
            throw new RenderException('Invalid parallax value or stop order.');
        }

        return $number;
    }

    /**
     * @param   mixed  $value  A portable scroll effect.
     * @return  \stdClass  Ordered, closed data for the published enhancement.
     * @throws  RenderException  For malformed stops, offsets or options.
     * @since   0.13.0
     */
    private static function scrollEffects(mixed $value): \stdClass
    {
        $ranges = [
            'x' => [-4096, 4096], 'y' => [-4096, 4096], 'rotate' => [-3600, 3600],
            'scale' => [0, 1000], 'opacity' => [0, 100], 'blur' => [0, 100],
        ];
        $keys = ['origin', 'target', 'easing', 'breakpoint', 'zIndex', 'start', 'end'];
        if (!$value instanceof \stdClass || array_diff_key((array) $value, $ranges, array_flip($keys)) !== []) {
            throw new RenderException('Invalid parallax settings.');
        }
        $result = [];
        foreach ($ranges as $name => [$min, $max]) {
            if (!property_exists($value, $name)) {
                continue;
            }
            $track = $value->{$name};
            if (!is_array($track) || !array_is_list($track) || count($track) < 2 || count($track) > 12) {
                throw new RenderException('Invalid parallax stop count.');
            }
            $position = -1;
            foreach ($track as $stop) {
                if (!$stop instanceof \stdClass || array_diff(array_keys((array) $stop), ['position', 'value', 'unit']) !== []) {
                    throw new RenderException('Invalid parallax stop.');
                }
                $position = self::bounded($stop->position ?? null, $position + 1, 100);
                $item = ['position' => $position, 'value' => self::bounded($stop->value ?? null, $min, $max)];
                if (property_exists($stop, 'unit')) {
                    if (($name !== 'x' && $name !== 'y') || !in_array($stop->unit, ['px', '%', 'vw', 'vh'], true)) {
                        throw new RenderException('Invalid translation unit.');
                    }
                    $item['unit'] = $stop->unit;
                }
                $result[$name][] = $item;
            }
        }
        if ($result === []) {
            throw new RenderException('Missing parallax effect.');
        }
        if (property_exists($value, 'origin')) {
            $origin = $value->origin;
            if (!is_string($origin) || !preg_match('/^(top|center|bottom) (left|center|right)$/D', $origin)) {
                throw new RenderException('Invalid transform origin.');
            }
            $result['origin'] = $origin;
        }
        if (property_exists($value, 'target')) {
            if (!in_array($value->target, ['element', 'parent'], true)) {
                throw new RenderException('Invalid scroll target.');
            }
            $result['target'] = $value->target;
        }
        foreach (['easing' => [-100, 100], 'breakpoint' => [0, 4096]] as $key => $bounds) {
            if (property_exists($value, $key)) {
                $result[$key] = self::bounded($value->{$key}, ...$bounds);
            }
        }
        if (property_exists($value, 'zIndex')) {
            if (!is_bool($value->zIndex)) {
                throw new RenderException('Invalid stacking order.');
            }
            $result['zIndex'] = $value->zIndex;
        }
        foreach (['start', 'end'] as $key) {
            if (!property_exists($value, $key)) {
                continue;
            }
            $offset = $value->{$key};
            $units = ['px' => 4096, 'vh' => 200, 'percent' => 200];
            if (!$offset instanceof \stdClass || array_diff_key((array) $offset, $units) !== []) {
                throw new RenderException('Invalid scroll offset.');
            }
            $parts = [];
            foreach ($units as $unit => $bound) {
                if (property_exists($offset, $unit)) {
                    $parts[$unit] = self::bounded($offset->{$unit}, -$bound, $bound);
                }
            }
            $result[$key] = (object) $parts;
        }

        return (object) $result;
    }

    /**
     * Compile bounded animation parameters. Scroll-linked parallax includes
     * the same time-based fallback as Studio, and every effect respects the
     * reader's reduced-motion preference.
     *
     * @param   mixed   $value  Node motion parameters or the empty object.
     * @param   string  $scope  CSS-safe scope generated from the node id.
     * @param   string  $kind   Accepted, non-disabled design animation.
     * @param   mixed   $site   Optional website motion defaults.
     * @return  string  Scoped keyframes, or no rules for invalid settings.
     * @since   0.10.0
     */
    private static function motionCss(mixed $value, string $scope, string $kind, mixed $site): string
    {
        if ($value instanceof \stdClass && property_exists($value, 'parallax')) {
            if ($kind === 'parallax') {
                return '';
            }
            $value = clone $value;
            unset($value->parallax);
        }
        $defaults = ['duration' => 450, 'delay' => 0, 'distance' => 24, 'direction' => 'up', 'easing' => 'ease-out'];
        if (
            !$value instanceof \stdClass
            || count((array) $value) > count($defaults)
            || array_diff_key((array) $value, $defaults) !== []
        ) {
            return '';
        }
        $motion = (array) $value + ($site instanceof \stdClass ? (array) $site : []) + $defaults;
        $duration = Properties::integerProperty($motion['duration'], 100, 5000, -1);
        $delay = Properties::integerProperty($motion['delay'], 0, 5000, -1);
        $distance = Properties::integerProperty($motion['distance'], 1, 150, -1);
        $direction = Properties::enumProperty($motion['direction'], ['up', 'down', 'left', 'right'], '');
        $easing = Properties::enumProperty($motion['easing'], ['linear', 'ease', 'ease-in', 'ease-out', 'ease-in-out'], '');
        if ($duration < 0 || $delay < 0 || $distance < 0 || $direction === '' || $easing === '') {
            return '';
        }

        $axis = $direction === 'up' || $direction === 'down' ? 'Y' : 'X';
        $offset = $direction === 'down' || $direction === 'right' ? -$distance : $distance;
        $shifted = 'transform:translate' . $axis . '(' . $offset . 'px)';
        $target = '[data-studio-scope=' . $scope . '][data-studio-animation]';
        $name = 'studio-' . $scope;
        $css = '@media (prefers-reduced-motion:no-preference){@keyframes ' . $name . '{';
        if ($kind === 'parallax') {
            $end = 'transform:translate' . $axis . '(' . -$offset . 'px)';

            // Timed replay returns to rest. Scroll-driven motion uses the full range.
            return $css . '25%{' . $shifted . '}75%{' . $end . '}}'
                . $target . '{animation:' . $name . ' 900ms ease-in-out}'
                . '@supports (animation-timeline:view()){@keyframes ' . $name . '-scroll{from{' . $shifted . '}to{' . $end . '}}'
                . $target . ':not([data-studio-play]){animation-timeline:view();animation-name:' . $name . '-scroll;'
                . 'animation-duration:auto;animation-timing-function:linear;animation-fill-mode:both}}}';
        }
        $start = match ($kind) {
            'slide' => ';' . $shifted,
            'scale' => ';transform:scale(.85)',
            default => '',
        };

        return $css . 'from{opacity:0' . $start . '}}'
            . $target . '{animation:' . $name . ' ' . $duration . 'ms ' . $easing . ' ' . $delay . 'ms backwards;transition:none}'
            . $target . '[data-studio-motion]:not([data-studio-motion-visible]){animation-play-state:paused}}';
    }

    /**
     * The node's inner markup from its coordinate-bound renderer. Draft
     * policy keeps the reference's bounded unknown-type fallback. Strict
     * published policy refuses a missing, ambiguous, or unregistered lock.
     *
     * @param   \stdClass    $node   The decoded Blueprint node.
     * @param   string       $type   The node's block type identifier.
     * @param   string       $scope  The node's CSS-safe scope token.
     * @param   RenderState  $state  The per-render accumulation.
     * @return  string  Escaped inner markup for the node.
     * @throws  RenderException  When strict policy cannot resolve exactly.
     *
     * @since   0.2.0
     */
    private function renderType(\stdClass $node, string $type, string $scope, RenderState $state): string
    {
        $version = Properties::stringValue($node->version ?? null);
        $coordinate = $state->blockCoordinates[$type . "\0" . $version] ?? null;
        if ($state->context->policy === RenderPolicy::RequireRegistered) {
            if (!$coordinate instanceof BlockCoordinate) {
                throw new RenderException('A published node has no unambiguous dependency lock.');
            }
            $renderer = $this->registry->rendererFor($coordinate);
            if ($renderer === null) {
                throw new RenderException('A published node renderer is unavailable at its exact coordinate.');
            }

            return $renderer->render($node, $scope, $state);
        }
        $renderer = $coordinate instanceof BlockCoordinate
            ? $this->registry->rendererFor($coordinate)
            : null;
        $renderer ??= $this->registry->draftRendererFor($type, $version);
        if ($renderer === null) {
            return '<p role="status">Unsupported Studio block ' . SafeMarkup::escapeHtml($type) . '</p>';
        }

        return $renderer->render($node, $scope, $state);
    }

    /**
     * Index a Blueprint's exact type/version/revision block locks.
     *
     * Duplicate type/version keys are retained as null ambiguity so strict
     * policy fails closed before any markup is returned.
     *
     * @param   \stdClass  $document  Decoded Blueprint.
     *
     * @return  array<string, BlockCoordinate|null>  Lock index.
     *
     * @throws  RenderException  When the lock shape is malformed.
     *
     * @since   0.2.0
     */
    private static function blockCoordinates(\stdClass $document): array
    {
        $dependencyLock = $document->dependencyLock ?? null;
        if ($dependencyLock === null) {
            return [];
        }
        $blocks = $dependencyLock instanceof \stdClass ? ($dependencyLock->blocks ?? null) : null;
        if (!is_array($blocks) || !array_is_list($blocks) || count($blocks) > 1000) {
            throw new RenderException('A Blueprint block dependency lock must be a list of at most 1000 entries.');
        }
        $coordinates = [];
        foreach ($blocks as $block) {
            if (
                !$block instanceof \stdClass
                || !is_string($block->type ?? null)
                || !is_string($block->version ?? null)
                || !is_string($block->revision ?? null)
            ) {
                throw new RenderException('A Blueprint block dependency coordinate is malformed.');
            }
            try {
                $coordinate = new BlockCoordinate($block->type, $block->version, $block->revision);
            } catch (\InvalidArgumentException $exception) {
                throw new RenderException('A Blueprint block dependency coordinate is invalid.', 0, $exception);
            }
            $key = $coordinate->versionKey();
            $coordinates[$key] = array_key_exists($key, $coordinates) ? null : $coordinate;
        }

        return $coordinates;
    }

    /**
     * The node's `data-studio-*` presentation attributes from its stored
     * design intent. Only the contract's closed, enumerated design choices
     * can appear; intent that fails the closed grammar yields no attributes
     * at all rather than an error. An animation other than `none` also
     * records a motion enhancement request.
     *
     * @param   \stdClass    $node   The decoded Blueprint node.
     * @param   string       $scope  The node's CSS-safe scope token.
     * @param   RenderState  $state  The per-render accumulation.
     * @return  string  The escaped attribute fragment; empty for no intent.
     * @since   0.1.0
     */
    private function presentationAttributes(\stdClass $node, string $scope, RenderState $state): string
    {
        $properties = $node->properties ?? null;
        if (!$properties instanceof \stdClass || !property_exists($properties, 'design')) {
            return '';
        }
        try {
            $intent = ProductionValues::parsePresentationIntent($properties->design);
        } catch (\Throwable) {
            return '';
        }
        $intentMembers = get_object_vars($intent);
        $animation = $intentMembers['animation'] ?? null;
        if ($animation !== null && !is_string($animation)) {
            return '';
        }
        $scroll = null;
        if ($animation !== null && $animation !== 'none') {
            $local = $node->motion ?? new \stdClass();
            $site = $state->context->siteStyle->motion ?? null;
            if ($animation === 'parallax' && $state->context->visualStyles) {
                try {
                    $scroll = self::scrollSettings($local, $site);
                    $custom = ($local instanceof \stdClass && isset($local->parallax))
                        || ($site instanceof \stdClass && isset($site->parallax));
                    if (!$custom) {
                        $state->css[] = self::motionCss($local, $scope, $animation, $site);
                    }
                    $state->enhance('parallax', $node, $scope);
                } catch (RenderException) {
                    // Leave a malformed draft readable with no active effect.
                }
            } else {
                if ($state->context->visualStyles) {
                    $state->css[] = self::motionCss($local, $scope, $animation, $site);
                }
                $state->enhance('motion', $node, $scope, ['animation' => $animation]);
            }
        }
        $visibility = $intentMembers['visibility'] ?? null;
        $visibilityMembers = $visibility instanceof \stdClass ? get_object_vars($visibility) : [];
        $attributes = [
            ['align', $intentMembers['align'] ?? null],
            ['animation', $animation],
            ['height', $intentMembers['height'] ?? null],
            ['inverse', $intentMembers['inverse'] ?? null],
            ['margin', $intentMembers['margin'] ?? null],
            ['parallax', $scroll],
            ['marker', $intentMembers['marker'] ?? null],
            ['padding', $intentMembers['padding'] ?? null],
            ['position', $intentMembers['position'] ?? null],
            ['print', $intentMembers['print'] ?? null],
            ['scroll', $intentMembers['scrolling'] ?? null],
            ['visible-compact', $visibilityMembers['compact'] ?? null],
            ['visible-medium', $visibilityMembers['medium'] ?? null],
            ['visible-expanded', $visibilityMembers['expanded'] ?? null],
            ['width', $intentMembers['width'] ?? null],
        ];
        $out = '';
        foreach ($attributes as [$name, $value]) {
            if ($value === null) {
                continue;
            }
            if (!is_bool($value) && !is_string($value)) {
                return '';
            }
            $text = is_bool($value) ? ($value ? 'true' : 'false') : (string) $value;
            $out .= ' data-studio-' . $name . '="' . SafeMarkup::escapeAttribute($text) . '"';
        }

        return $out;
    }

    /**
     * The deterministic CSS-safe scope token for a schema-valid node id:
     * `s` followed by the id's lowercase hex bytes, so distinct ids can
     * never collide and the token needs no CSS escaping anywhere.
     *
     * @param   string  $nodeId  The node id; must match the schema's stable
     *     identifier grammar (an alphanumeric first character, then at most
     *     239 further characters of `[A-Za-z0-9._:/-]`).
     * @return  string  The scope token, identical for identical ids.
     * @throws  RenderException  When the id fails the identifier grammar.
     * @since   0.1.0
     */
    public static function scopeFor(string $nodeId): string
    {
        if (preg_match('%^[A-Za-z0-9][A-Za-z0-9._:/-]{0,239}$%u', $nodeId) !== 1) {
            throw new RenderException('Studio node id must be a schema-valid stable identifier.');
        }

        return 's' . bin2hex($nodeId);
    }

    /**
     * The short block name emitted in `data-studio-block`: the type with
     * its namespace prefix removed up to the first slash, or the whole
     * type when it carries no slash.
     *
     * @param   string  $type  The block type identifier.
     * @return  string  The type's short name.
     * @since   0.1.0
     */
    private static function blockName(string $type): string
    {
        $position = strpos($type, '/');

        return $position === false ? $type : substr($type, $position + 1);
    }
}
