<?php

declare(strict_types=1);

namespace Kumwe\Producer\Render;

/**
 * Mutable per-render accumulation shared by the block renderers.
 *
 * Collects generated per-node CSS and enhancement requests in document
 * order, and offers block renderers the engine services they need: child
 * slot rendering, binding resolution, and vetted media resolution. One
 * instance lives for exactly one render and is never reused.
 *
 * @since   0.1.0
 */
final class RenderState
{
    /**
     * Compiled per-node scoped stylesheets in encounter (document) order;
     * the composition renderer prepends the base stylesheet and drops
     * empty entries when assembling the result.
     *
     * @var list<string>
     *
     * @since   0.1.0
     */
    public array $css = [];

    /**
     * Every enhancement request so far, in document order — the order the
     * conformance corpus fixes.
     *
     * @var list<Enhancement>
     *
     * @since   0.1.0
     */
    public array $enhancements = [];

    /**
     * Preview markers consumed by rendered nodes, for exact inventory
     * reconciliation after the walk.
     *
     * @var array<string, true>
     *
     * @since   0.2.0
     */
    public array $previewMarkers = [];

    /**
     * Nodes suppressed by a hidden binding resolution.
     *
     * @var array<string, true>
     *
     * @since   0.2.0
     */
    private array $hiddenNodes = [];

    /**
     * Named disclosure groups keyed only by their immediate child objects.
     *
     * @var array<int, string>
     * @since   0.9.0+ (unreleased)
     */
    private array $accordionGroups = [];

    /**
     * Validated text defaults for this document only. No inherited choice
     * is copied onto a node or written to the host's linked content.
     *
     * @var array<string, array<string, string>>
     * @since   0.9.0+ (unreleased)
     */
    private readonly array $pageTypography;

    /**
     * @param   RenderContext        $context   The host authority for this
     *     render.
     * @param   CompositionRenderer  $renderer  The engine that walks child
     *     nodes on this state's behalf.
     * @param   array<string, BlockCoordinate|null>  $blockCoordinates  Exact
     *     type/version locks from the Blueprint; null marks ambiguity.
     * @param   ?\stdClass  $pageTypography  Optional document text defaults.
     * @since   0.1.0
     */
    public function __construct(
        public readonly RenderContext $context,
        private readonly CompositionRenderer $renderer,
        public readonly array $blockCoordinates = [],
        ?\stdClass $pageTypography = null,
    ) {
        $this->pageTypography = $context->visualStyles ? self::typographyLayer($pageTypography) : [];
    }

    /**
     * Overlay each local choice on its matching page choice. Missing choices
     * stay out of the rule so the host theme can supply them.
     *
     * @param   mixed  $local  Optional node typography.
     * @return  array<string, string>  Trusted CSS in renderer-web declaration order.
     * @since   0.9.0+ (unreleased)
     */
    public function textDeclarationsFor(mixed $local): array
    {
        if (!$this->context->visualStyles) {
            return [];
        }
        if ($local === null && $this->pageTypography === []) {
            return [];
        }
        $overrides = self::typographyLayer($local);
        $styles = [];
        foreach (['heading', 'body'] as $part) {
            $effective = ($overrides[$part] ?? []) + ($this->pageTypography[$part] ?? []);
            if ($effective === []) {
                continue;
            }
            $ordered = [];
            foreach (['color', 'font', 'style', 'weight', 'decoration'] as $key) {
                if (isset($effective[$key])) {
                    $ordered[] = $effective[$key];
                }
            }
            $styles[$part] = implode(';', $ordered);
        }

        return $styles;
    }

    /**
     * Validate one complete layer independently. A malformed node may not
     * hide valid page defaults, or vice versa.
     *
     * @param   mixed  $value  Decoded document or node typography.
     * @return  array<string, array<string, string>>  Declarations by part and setting.
     * @since   0.9.0+ (unreleased)
     */
    private static function typographyLayer(mixed $value): array
    {
        if (
            !$value instanceof \stdClass
            || count((array) $value) > 2
            || array_diff_key((array) $value, ['heading' => true, 'body' => true]) !== []
        ) {
            return [];
        }
        $layer = [];
        foreach (['heading', 'body'] as $part) {
            if (!property_exists($value, $part)) {
                continue;
            }
            $declarations = self::textDeclarations($value->{$part});
            if ($declarations === null) {
                return [];
            }
            $layer[$part] = $declarations;
        }

        return $layer;
    }

    /**
     * Only exact RGB colours and fixed local font, emphasis and decoration
     * choices can become declarations. No free-form CSS or font URLs.
     *
     * @param   mixed  $style  One decoded heading or body override.
     * @return  array<string, string>|null  Compiled declarations or null for invalid input.
     * @since   0.9.0+ (unreleased)
     */
    private static function textDeclarations(mixed $style): ?array
    {
        if (!$style instanceof \stdClass || count((array) $style) > 5) {
            return null;
        }
        $declarations = [];
        if (property_exists($style, 'color')) {
            if (!is_string($style->color) || preg_match('/^#[0-9a-fA-F]{6}$/D', $style->color) !== 1) {
                return null;
            }
            $declarations['color'] = 'color:' . $style->color;
        }
        $choices = [
            'font' => ['font-family', [
                'system' => 'system-ui,sans-serif',
                'sans' => 'Arial,Helvetica,sans-serif',
                'serif' => 'Georgia,serif',
                'classic' => '"Times New Roman",Times,serif',
                'mono' => 'ui-monospace,monospace',
            ]],
            'style' => ['font-style', ['normal' => 'normal', 'italic' => 'italic']],
            'weight' => ['font-weight', ['regular' => '400', 'medium' => '500', 'bold' => '700']],
            'decoration' => ['text-decoration', [
                'none' => 'none',
                'underline' => 'underline',
                'line-through' => 'line-through',
                'overline' => 'overline',
            ]],
        ];
        foreach ($choices as $key => [$property, $allowed]) {
            if (!property_exists($style, $key)) {
                continue;
            }
            $selection = $style->{$key};
            if (!is_string($selection) || !isset($allowed[$selection])) {
                return null;
            }
            $declarations[$key] = $property . ':' . $allowed[$selection];
        }

        return count((array) $style) === count($declarations) ? $declarations : null;
    }

    /**
     * Record one enhancement request for a node, in document order. The
     * node's stored id is captured as-is; nothing is deduplicated here.
     *
     * @param   string     $kind   The behavior name from the reference
     *     runtime's closed vocabulary.
     * @param   \stdClass  $node   The requesting node.
     * @param   string     $scope  The node's CSS-safe scope token.
     * @param   array<string, mixed>  $details  Behavior-specific
     *     configuration for the runtime.
     * @since   0.1.0
     */
    public function enhance(string $kind, \stdClass $node, string $scope, array $details = []): void
    {
        $this->enhancements[] = new Enhancement(
            $kind,
            Properties::stringValue($node->id ?? null),
            $scope,
            $details
        );
    }

    /**
     * Render child nodes through the engine, accumulating their CSS and
     * enhancements on this state.
     *
     * @param   list<\stdClass>  $nodes  Decoded Blueprint nodes.
     * @return  string  The nodes' escaped markup, in document order.
     * @throws  RenderException  When a node is structurally unusable, as in
     *     {@see CompositionRenderer::renderNodes()}.
     * @since   0.1.0
     */
    public function renderNodes(array $nodes): string
    {
        return $this->renderer->renderNodes($nodes, $this);
    }

    /**
     * Render every node in one named slot of a node; a missing or
     * malformed slot renders as the empty string, never an error.
     *
     * @param   \stdClass  $node  The parent node.
     * @param   string     $slot  The slot name.
     * @return  string  The slot's escaped markup, in document order.
     * @throws  RenderException  When a child node is structurally unusable.
     * @since   0.1.0
     */
    public function renderChildren(\stdClass $node, string $slot): string
    {
        $children = $this->slotNodes($node, $slot);
        if (
            $this->context->visualStyles
            && ($node->type ?? null) === BlockTypes::ACCORDION
            && $slot === 'items'
            && count($children) > 1
            && Properties::property($node, 'allow-multiple') !== true
        ) {
            $group = 'studio-' . CompositionRenderer::scopeFor(Properties::stringValue($node->id ?? null));
            foreach ($children as $child) {
                $this->accordionGroups[spl_object_id($child)] = $group;
            }
            try {
                return $this->renderNodes($children);
            } finally {
                foreach ($children as $child) {
                    unset($this->accordionGroups[spl_object_id($child)]);
                }
            }
        }

        return $this->renderNodes($children);
    }

    /**
     * Get a native details group name for exclusive accordion siblings.
     *
     * @param   \stdClass  $node  Accordion item being rendered.
     * @return  ?string  The group name, or null for independent disclosures.
     * @since   0.9.0+ (unreleased)
     */
    public function accordionGroup(\stdClass $node): ?string
    {
        return $this->accordionGroups[spl_object_id($node)] ?? null;
    }

    /**
     * The stored children of one named slot; a missing or non-array slot
     * yields the empty list.
     *
     * @param   \stdClass  $node  The parent node.
     * @param   string     $slot  The slot name.
     * @return  list<\stdClass>  The slot's stored child nodes.
     * @since   0.1.0
     */
    public function slotNodes(\stdClass $node, string $slot): array
    {
        $children = $node->slots->{$slot} ?? null;
        if (!is_array($children) || !array_is_list($children)) {
            return [];
        }
        $nodes = [];
        foreach ($children as $child) {
            if (!$child instanceof \stdClass) {
                throw new RenderException('Blueprint nodes must be decoded objects.');
            }
            $nodes[] = $child;
        }

        return $nodes;
    }

    /**
     * Resolve a node port without conflating null, hidden, and unavailable.
     *
     * @param   \stdClass  $node  The bound node.
     * @param   string     $port  The port name.
     * @return  BindingResolution  Closed trusted outcome.
     *
     * @since   0.2.0
     */
    public function bindingResolution(\stdClass $node, string $port): BindingResolution
    {
        $resolver = $this->context->resolveBinding;
        if ($resolver !== null) {
            $candidate = $resolver($node, $port);
            $resolution = $candidate instanceof BindingResolution
                ? $candidate
                : BindingResolution::available($candidate);
        } else {
            $binding = $node->bindings->{$port} ?? null;
            $source = $binding instanceof \stdClass ? ($binding->source ?? null) : null;
            $resolution = $source instanceof \stdClass
                && ($source->kind ?? null) === 'static-value'
                && property_exists($source, 'value')
                ? BindingResolution::available($source->value)
                : BindingResolution::unavailable();
        }
        if ($resolution->isHidden()) {
            $id = Properties::stringValue($node->id ?? null);
            $this->hiddenNodes["node\0" . $id] = true;
        }

        return $resolution;
    }

    /**
     * The available value bound to a node port, or null for hidden and
     * unavailable outcomes.
     *
     * Call {@see bindingResolution()} when available null must remain
     * distinct. This convenience method preserves the renderer-web
     * catalog's value-oriented block API.
     *
     * @param   \stdClass  $node  The bound node.
     * @param   string     $port  The port name.
     *
     * @return  mixed  Available value, or null.
     *
     * @since   0.1.0
     */
    public function bindingValue(\stdClass $node, string $port): mixed
    {
        return $this->bindingResolution($node, $port)->value();
    }

    /**
     * Whether binding policy has hidden one node during rendering.
     *
     * @param   string  $nodeId  Stable Blueprint node identity.
     *
     * @return  bool  True when at least one binding resolved hidden.
     *
     * @since   0.2.0
     */
    public function isNodeHidden(string $nodeId): bool
    {
        return isset($this->hiddenNodes["node\0" . $nodeId]);
    }

    /**
     * Vet an image exactly once before adding any fit or focal-point CSS.
     * Selectors come exclusively from the block type and rendered position.
     *
     * @param   \stdClass  $node   Owning image, card, gallery or cover.
     * @param   mixed      $value  Bound media reference.
     * @param   int        $slide  Position among the admitted gallery items.
     * @return  ?ResolvedMedia  The vetted image, or null when unavailable.
     * @since   0.9.0+ (unreleased)
     */
    public function resolvedImage(\stdClass $node, mixed $value, int $slide = 0): ?ResolvedMedia
    {
        $media = $this->resolvedMedia($value);
        if (!$this->context->visualStyles || $media === null || !$value instanceof \stdClass) {
            return $media;
        }

        $type = $node->type ?? null;
        $selector = match ($type) {
            BlockTypes::IMAGE => 'figure',
            BlockTypes::CARD => $media->caption !== null && $media->caption !== '' ? 'article>figure' : 'article',
            BlockTypes::COVER => '[data-studio-cover]',
            BlockTypes::GALLERY => '[data-studio-gallery] [data-studio-slide="' . $slide . '"]'
                . (Properties::property($node, 'lightbox') === true ? '>a' : ''),
            default => '',
        };
        $intent = $value->renditionIntent ?? null;
        $hasIntent = $intent instanceof \stdClass && property_exists($intent, 'fit');
        $properties = $node->properties ?? null;
        $responsive = $node->responsive ?? null;
        $hasFit = $type === BlockTypes::IMAGE && (
            ($properties instanceof \stdClass && property_exists($properties, 'fit'))
            || ($responsive instanceof \stdClass && property_exists($responsive, 'fit'))
        );
        if ($selector === '' || (!$hasIntent && !$hasFit && !property_exists($value, 'focalPoint'))) {
            return $media;
        }
        $point = $value->focalPoint ?? null;
        $scope = CompositionRenderer::scopeFor(Properties::stringValue($node->id ?? null));
        $x = self::focalPercent($point instanceof \stdClass ? ($point->x ?? null) : null);
        $y = self::focalPercent($point instanceof \stdClass ? ($point->y ?? null) : null);
        $size = $type === BlockTypes::COVER ? '' : 'display:block;width:100%;height:auto;aspect-ratio:16/9;';
        $style = static function (mixed $candidate) use ($scope, $selector, $size, $x, $y): string {
            $fit = Properties::enumProperty($candidate, ['contain', 'scale-down', 'fill'], 'cover');

            return '[data-studio-scope=' . $scope . '][data-studio-block]>' . $selector . '>img{'
                . $size . 'object-fit:' . $fit . ';object-position:' . $x . '% ' . $y . '%}';
        };
        $this->css[] = $type !== BlockTypes::IMAGE || $hasIntent
            ? $style($intent instanceof \stdClass ? ($intent->fit ?? null) : null)
            : Properties::responsiveStyles($node, static fn (callable $read): string => $style($read('fit')));

        return $media;
    }

    /**
     * Percentage with at most two decimal places, centred for invalid
     * coordinates. Match Math.round on the non-negative scaled value.
     *
     * @param   mixed  $value  Normalized coordinate between zero and one.
     * @return  string  Locale-independent percentage number.
     * @since   0.9.0+ (unreleased)
     */
    private static function focalPercent(mixed $value): string
    {
        if ((!is_float($value) && !is_int($value)) || !is_finite($value) || $value < 0 || $value > 1) {
            return '50';
        }
        $scaled = $value * 10000;
        $rounded = floor($scaled) + ($scaled - floor($scaled) >= 0.5 ? 1 : 0);

        return (string) ($rounded / 100);
    }

    /**
     * Resolve a media-reference value through the host and vet the
     * resolved URL through {@see SafeMarkup::safeMediaUrl()} under the
     * context's blob authority. Anything unresolvable or unsafe — a
     * non-reference value, no host resolver, a refused URL — is simply
     * unavailable, and the owning block renders its fallback.
     *
     * @param   mixed  $value  The bound value; only a media-reference
     *     object with a string assetId can resolve.
     * @return  ?ResolvedMedia  The vetted media, or null when unavailable.
     * @since   0.1.0
     */
    public function resolvedMedia(mixed $value): ?ResolvedMedia
    {
        if (
            !$value instanceof \stdClass
            || ($value->kind ?? null) !== 'media-reference'
            || !is_string($value->assetId ?? null)
        ) {
            return null;
        }
        $resolver = $this->context->resolveMedia;
        if ($resolver === null) {
            return null;
        }
        $media = $resolver($value);
        if (!$media instanceof ResolvedMedia) {
            return null;
        }
        $safe = SafeMarkup::safeMediaUrl($media, $this->context->allowBlobMedia);

        return $safe === null ? null : $media->withSrc($safe);
    }
}
