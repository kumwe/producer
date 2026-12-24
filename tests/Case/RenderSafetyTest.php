<?php

/**
 * The renderer's security discipline under hostile input.
 *
 * Escaping of stored text and attributes, the closed URL allowlist, blob
 * media policy, the unknown-block fallback, safe-markup fail-closed
 * behavior, node id validation, and deterministic output.
 *
 * @since 0.2.0
 */

declare(strict_types=1);

namespace Kumwe\Producer\Tests\Case;

use Kumwe\Producer\Canonical\CanonicalJson;
use Kumwe\Producer\Render\BindingResolution;
use Kumwe\Producer\Render\Block\TextBlocks;
use Kumwe\Producer\Render\BlockCoordinate;
use Kumwe\Producer\Render\BlockRendererRegistry;
use Kumwe\Producer\Render\CompositionRenderer;
use Kumwe\Producer\Render\RenderContext;
use Kumwe\Producer\Render\RenderException;
use Kumwe\Producer\Render\ResolvedMedia;
use Kumwe\Producer\Render\RenderPolicy;
use Kumwe\Producer\Render\SafeMarkup;
use Kumwe\Producer\Tests\TestCase;

final class RenderSafetyTest extends TestCase
{
    public function testEscapesHostileTextEverywhere(): void
    {
        $hostile = '<img src=x onerror=alert(1)>"&\'';
        $result = (new CompositionRenderer())->render(
            [self::node('hostile-heading', 'studio.core/heading', ['level' => 2], [], ['text' => $hostile])]
        );
        $this->assertStringContains('&lt;img src=x onerror=alert(1)&gt;"&amp;\'', $result->html, 'Text content must be escaped.');
        $this->assertStringExcludes('<img', $result->html, 'Hostile markup must never survive as markup.');
    }

    public function testEscapesHostileAttributeValues(): void
    {
        $context = new RenderContext(
            resolveMedia: static fn (\stdClass $reference): ResolvedMedia => new ResolvedMedia(
                src: 'https://cdn.example.test/a.png',
                altText: '"><script>alert(1)</script>',
            ),
        );
        $result = (new CompositionRenderer())->render(
            [self::node('hostile-image', 'studio.core/image', [], [], [
                'asset' => (object) ['kind' => 'media-reference', 'assetId' => 'a'],
            ])],
            $context
        );
        $this->assertStringContains('alt="&quot;&gt;&lt;script&gt;alert(1)&lt;/script&gt;"', $result->html, 'Attribute values must be escaped.');
        $this->assertStringExcludes('<script', $result->html, 'Attribute injection must be impossible.');
    }

    public function testVetsUrlsThroughTheClosedAllowlist(): void
    {
        $this->assertSame('/path?a=1', SafeMarkup::safeUrl('/path?a=1'), 'Site-relative URLs pass.');
        $this->assertSame('#anchor', SafeMarkup::safeUrl('#anchor'), 'Fragment URLs pass.');
        $this->assertSame('https://example.test/x', SafeMarkup::safeUrl('https://example.test/x'), 'https URLs pass.');
        $this->assertSame('https://example.test:8443/x', SafeMarkup::safeUrl('https://example.test:8443/x'), 'https URLs with ports pass.');
        foreach (
            [
                'javascript:alert(1)',
                'data:text/html,<script>alert(1)</script>',
                'http://example.test/x',
                'vbscript:x',
                'https:example',
                'blob:https://example.test/x',
                ' https://example.test/x',
            ] as $unsafe
        ) {
            $this->assertSame(null, SafeMarkup::safeUrl($unsafe), "URL must be refused: {$unsafe}");
        }
    }

    public function testRefusedActionUrlRendersInertText(): void
    {
        $result = (new CompositionRenderer())->render(
            [self::node('unsafe-action', 'studio.core/call-to-action', ['href' => 'javascript:alert(1)'], [], ['label' => 'Go'])]
        );
        $this->assertStringContains('<span data-studio-part="action">Go</span>', $result->html, 'A refused URL must render as inert text.');
        $this->assertStringExcludes('javascript:', $result->html, 'The refused URL must never be emitted.');
        $this->assertStringExcludes('href=', $result->html, 'No href may be emitted for a refused URL.');
    }

    public function testBlobMediaIsDeniedByDefaultAndActiveTypesAlways(): void
    {
        $blob = new ResolvedMedia(src: 'blob:https://example.test/asset-1', mediaType: 'image/png');
        $this->assertSame(null, SafeMarkup::safeMediaUrl($blob, false), 'Blob URLs are denied without host authority.');
        $this->assertSame($blob->src, SafeMarkup::safeMediaUrl($blob, true), 'Blob URLs pass under explicit authority.');
        $svg = new ResolvedMedia(src: 'blob:https://example.test/asset-2', mediaType: 'image/svg+xml');
        $this->assertSame(null, SafeMarkup::safeMediaUrl($svg, true), 'Active SVG blobs stay denied.');
        $html = new ResolvedMedia(src: 'blob:https://example.test/asset-3', mediaType: 'TEXT/HTML');
        $this->assertSame(null, SafeMarkup::safeMediaUrl($html, true), 'HTML blobs stay denied case-insensitively.');
        $data = new ResolvedMedia(src: 'data:image/png;base64,AAAA', mediaType: 'image/png');
        $this->assertSame(null, SafeMarkup::safeMediaUrl($data, true), 'data: URLs are always denied.');
    }

    public function testUnknownBlockRendersBoundedLabeledFallback(): void
    {
        $result = (new CompositionRenderer())->render([
            self::node('known', 'studio.core/heading', ['level' => 2], [], ['text' => 'Fine']),
            self::node('unknown', 'acme.custom/widget<script>', ['secret' => 'do-not-leak'], [], ['payload' => 'secret-value']),
        ]);
        $this->assertStringContains('Unsupported Studio block acme.custom/widget&lt;script&gt;', $result->html, 'The fallback must label the escaped type.');
        $this->assertStringContains('<h2 data-studio-part="heading">Fine</h2>', $result->html, 'The page render must still succeed.');
        $this->assertStringExcludes('do-not-leak', $result->html, 'Unknown block properties must not leak.');
        $this->assertStringExcludes('secret-value', $result->html, 'Unknown block bindings must not leak.');
        $this->assertStringExcludes('<script', $result->html, 'The fallback must escape the type id.');
    }

    public function testPreviewMarkersAreClosedAndReconciledExactly(): void
    {
        $marker = 'studio.preview/node/' . str_repeat('a', 64) . '/0';
        $node = self::node('preview-heading', 'studio.core/heading', [], [], ['text' => 'Preview']);
        $context = new RenderContext(previewMarkerMap: [$marker => 'preview-heading']);
        $result = (new CompositionRenderer())->render([$node], $context);
        $this->assertStringContains(
            'data-studio-preview-marker="' . $marker . '"',
            $result->html,
            'Producer owns the one fixed authoring marker attribute.',
        );
        $public = (new CompositionRenderer())->render([$node]);
        $this->assertStringExcludes('data-studio-preview-marker', $public->html, 'Public rendering stays marker-free.');
        $this->assertThrows(
            static fn (): mixed => (new CompositionRenderer())->render(
                [$node],
                new RenderContext(previewMarkerMap: [$marker => 'another-node']),
            ),
            RenderException::class,
            'A marker inventory that diverges from the tree is refused.',
        );
        $this->assertThrows(
            static fn (): RenderContext => new RenderContext(previewMarkerMap: ['invented' => 'preview-heading']),
            \InvalidArgumentException::class,
            'An invented marker is refused before markup.',
        );
    }

    public function testBindingResolutionPreservesHiddenUnavailableAndNull(): void
    {
        $node = self::node('hidden-heading', 'studio.core/heading', [], [], ['text' => 'must-not-resolve']);
        $result = (new CompositionRenderer())->render(
            [$node],
            new RenderContext(
                resolveBinding: static fn (): BindingResolution => BindingResolution::hidden(),
            ),
        );
        $this->assertStringContains('data-studio-node="hidden-heading"', $result->html, 'The marker wrapper remains.');
        $this->assertStringContains(' hidden>', $result->html, 'Hidden policy suppresses the wrapper semantically.');
        $this->assertStringExcludes('must-not-resolve', $result->html, 'A hidden resolution exposes no source value.');
        $this->assertSame(false, BindingResolution::unavailable()->isAvailable(), 'Unavailable stays distinct.');
        $this->assertSame(true, BindingResolution::available(null)->isAvailable(), 'Available null stays available.');
    }

    public function testPublishedPolicyRequiresExactRegisteredCoordinates(): void
    {
        $registry = new BlockRendererRegistry();
        $coordinate = new BlockCoordinate('studio.core/heading', '1.0.0', 'heading-r1');
        $registry->register($coordinate, new TextBlocks());
        $renderer = new CompositionRenderer($registry);
        $document = (object) [
            'dependencyLock' => (object) ['blocks' => [(object) [
                'revision' => 'heading-r1',
                'type' => 'studio.core/heading',
                'version' => '1.0.0',
            ]]],
            'roots' => [self::node(
                'published-heading',
                'studio.core/heading',
                [],
                [],
                ['text' => 'Published'],
            )],
        ];
        $strict = new RenderContext(policy: RenderPolicy::RequireRegistered);
        $result = $renderer->renderDocument($document, $strict);
        $this->assertStringContains('Published', $result->html, 'An exact trusted coordinate renders.');

        $mismatch = clone $document;
        $mismatch->dependencyLock = (object) ['blocks' => [(object) [
            'revision' => 'heading-r2',
            'type' => 'studio.core/heading',
            'version' => '1.0.0',
        ]]];
        $this->assertThrows(
            static fn (): mixed => $renderer->renderDocument($mismatch, $strict),
            RenderException::class,
            'Published rendering never falls through to another registered revision.',
        );
        $styled = new RenderContext(policy: RenderPolicy::RequireRegistered, visualStyles: true);
        $this->assertThrows(
            static fn (): mixed => $renderer->renderDocument($mismatch, $styled),
            RenderException::class,
            'The visual profile cannot bypass a published coordinate mismatch.',
        );
        $this->assertThrows(
            static function () use ($registry, $coordinate): void {
                $registry->register($coordinate, new TextBlocks());
            },
            RenderException::class,
            'Registration order cannot overwrite an exact trusted owner binding.',
        );

        $core = BlockRendererRegistry::withCoreCatalog();
        $implementation = $core->draftRendererFor('studio.core/heading', '1.0.0');
        $this->assertTrue(
            $implementation instanceof TextBlocks,
            'A core implementation is discoverable without inventing a definition revision.',
        );
        $this->assertSame(
            false,
            $core->supports($coordinate),
            'The draft catalog never claims that a renderer release is an admitted block lock.',
        );
    }

    public function testBlockCoordinatesUseTheExactContractGrammar(): void
    {
        $this->assertThrows(
            static fn (): BlockCoordinate => new BlockCoordinate('studio.core/heading', '1.0.0-01', 'heading-r1'),
            \InvalidArgumentException::class,
            'A numeric prerelease identifier cannot carry a leading zero.',
        );
        $this->assertThrows(
            static fn (): BlockCoordinate => new BlockCoordinate('studio..core/heading', '1.0.0', 'heading-r1'),
            \InvalidArgumentException::class,
            'A block type cannot use a relaxed local name grammar.',
        );
        $this->assertThrows(
            static fn (): BlockCoordinate => new BlockCoordinate('studio.core/heading', '1.0.0', "\xff"),
            \InvalidArgumentException::class,
            'A block revision must be valid UTF-8 before its length is measured.',
        );
    }

    public function testSafeMarkupFragmentFailsClosed(): void
    {
        $fragment = CanonicalJson::decode(
            '{"kind":"safe-markup-fragment","policy":"studio.rich-text/marketing","nodes":['
            . '{"kind":"element","tag":"p","children":[{"kind":"text","value":"a<b"}]},'
            . '{"kind":"element","tag":"a","attributes":{"href":"/doc"},"children":[{"kind":"text","value":"link"}]}]}'
        );
        $this->assertSame(
            '<p>a&lt;b</p><a href="/doc">link</a>',
            SafeMarkup::renderFragment($fragment),
            'Allowed structural markup must render escaped.'
        );

        $script = CanonicalJson::decode(
            '{"kind":"safe-markup-fragment","policy":"studio.rich-text/marketing","nodes":['
            . '{"kind":"element","tag":"script","children":[]}]}'
        );
        $this->assertThrows(
            static fn (): string => SafeMarkup::renderFragment($script),
            RenderException::class,
            'A disallowed tag must be refused.'
        );

        $unsafeHref = CanonicalJson::decode(
            '{"kind":"safe-markup-fragment","policy":"studio.rich-text/marketing","nodes":['
            . '{"kind":"element","tag":"a","attributes":{"href":"javascript:alert(1)"},"children":[]}]}'
        );
        $this->assertThrows(
            static fn (): string => SafeMarkup::renderFragment($unsafeHref),
            RenderException::class,
            'A forbidden URL must be refused.'
        );

        $badAttribute = CanonicalJson::decode(
            '{"kind":"safe-markup-fragment","policy":"studio.rich-text/marketing","nodes":['
            . '{"kind":"element","tag":"p","attributes":{"onclick":"x"},"children":[]}]}'
        );
        $this->assertThrows(
            static fn (): string => SafeMarkup::renderFragment($badAttribute),
            RenderException::class,
            'An attribute outside the allowlist must be refused.'
        );
    }

    public function testRefusesInvalidNodeIdentifiers(): void
    {
        $this->assertThrows(
            static fn (): mixed => (new CompositionRenderer())->render(
                [self::node('bad id"', 'studio.core/heading', [], [], [])]
            ),
            RenderException::class,
            'A node id outside the schema grammar must be refused.'
        );
    }

    public function testVisualStylesKeepDynamicBindingsAndScopedTextParts(): void
    {
        $node = self::node('card', 'studio.core/card', ['appearance' => 'bordered'], [], ['title' => 'Static fallback']);
        $node->typography = (object) [
            'heading' => (object) ['color' => '#aA00Bb', 'font' => 'classic', 'weight' => 'medium'],
            'body' => (object) ['style' => 'italic', 'decoration' => 'underline'],
        ];
        $renderer = new CompositionRenderer();
        $styled = $renderer->render([$node]);
        $this->assertStringContains('#aA00Bb', $styled->css, 'The default renderer includes local typography.');
        $this->assertStringContains('data-studio-card="bordered"', $styled->html, 'The default renderer styles cards.');
        $legacy = $renderer->render([$node], new RenderContext(visualStyles: false));
        $this->assertStringExcludes('#aA00Bb', $legacy->css, 'Disabling visual styles omits local typography.');
        $this->assertStringExcludes('data-studio-card=', $legacy->html, 'Disabling visual styles omits card decoration.');

        $context = new RenderContext(
            resolveBinding: static fn (\stdClass $node, string $port): mixed => match ($port) {
                'title' => BindingResolution::available('Current & live'),
                'summary' => 'A dynamic summary',
                default => BindingResolution::unavailable(),
            },
            visualStyles: true,
        );
        $result = $renderer->render([$node], $context);
        $this->assertStringContains('Current &amp; live', $result->html, 'The host value still wins and is escaped.');
        $this->assertStringExcludes('Static fallback', $result->html, 'Resolved content is never flattened to static data.');
        $this->assertStringContains('data-studio-card="bordered"', $result->html, 'The card surface is addressable.');
        $this->assertStringContains('border:var(--studio-card-border', $result->css, 'The surface has a visible border.');
        $this->assertStringContains(
            '[data-studio-scope=s63617264][data-studio-block][data-studio-node]>article>[data-studio-part=heading]'
                . '{color:#aA00Bb;font-family:"Times New Roman",Times,serif;font-weight:500}',
            $result->css,
            'The heading targets the card’s own title.',
        );
        $this->assertStringContains('font-style:italic;text-decoration:underline', $result->css, 'Body controls are independent.');
        $node->typography = (object) ['heading' => (object) ['color' => '#aA00Bb'], 'body' => (object) ['font' => 'url(x)']];
        $this->assertStringExcludes('#aA00Bb', $renderer->render([$node], $context)->css, 'Invalid body rejects both parts.');
        $node->typography = (object) ['heading' => (object) ['color' => "#aA00Bb\n"]];
        $this->assertStringExcludes('#aA00Bb', $renderer->render([$node], $context)->css, 'Only exact six-digit colours pass.');
    }

    public function testAdditionalStudioFontsPreserveOtherLocalDeclarations(): void
    {
        $node = self::node('heading', 'studio.core/heading', [], [], ['text' => 'News']);
        $renderer = new CompositionRenderer();
        foreach (
            [
            'inter' => 'Inter,sans-serif',
            'urbanist' => 'Urbanist,sans-serif',
            'roboto' => 'Roboto,sans-serif',
            'lato' => 'Lato,sans-serif',
            'montserrat' => 'Montserrat,sans-serif',
            'opensans' => '"Open Sans",sans-serif',
            'poppins' => 'Poppins,sans-serif',
            'raleway' => 'Raleway,sans-serif',
            'merriweather' => 'Merriweather,serif',
            'nunito' => 'Nunito,sans-serif',
            'verdana' => 'Verdana,sans-serif',
            'trebuchet' => '"Trebuchet MS",sans-serif',
            'tahoma' => 'Tahoma,sans-serif',
            'garamond' => 'Garamond,serif',
            ] as $font => $stack
        ) {
            $node->typography = (object) ['heading' => (object) ['font' => $font, 'weight' => 'bold']];
            $this->assertStringContains(
                'font-family:' . $stack . ';font-weight:700',
                $renderer->render([$node])->css,
                $font . ' must render the same bounded font stack as Studio.'
            );
        }
    }

    public function testSiteRolesFollowEachHeadingLevelAndResetOnlyStudioOrnaments(): void
    {
        $site = (object) ['typography' => (object) [
            'h1' => (object) [
                'default' => (object) ['font' => 'opensans', 'decoration' => 'bullet'],
                'secondary' => (object) ['color' => '#292A2B'],
                'tertiary' => (object) ['decoration' => 'line'],
                'ruleColor' => '#DECAFE', 'ruleWidth' => 5, 'ruleGap' => 7, 'ruleLength' => 45,
            ],
            'h2' => (object) ['default' => (object) ['color' => '#119977', 'font' => 'garamond']],
            'h3' => (object) ['secondary' => (object) ['font' => 'lato']],
            'body' => (object) ['default' => (object) ['font' => 'trebuchet', 'color' => '#a0b0c0']],
        ]];
        $heading = self::node('hero', 'studio.core/heading', ['level' => 1]);
        $heading->typography = (object) ['heading' => (object) ['decoration' => 'tertiary']];
        $card = self::node('card', 'studio.core/card');
        $doc = (object) [
            'roots' => [$heading, self::node('text', 'studio.core/heading'), $card],
            'typography' => (object) [
                'heading' => (object) ['color' => 'secondary', 'font' => 'secondary', 'weight' => 'medium'],
                'body' => (object) ['font' => 'default', 'color' => 'default', 'decoration' => 'underline'],
            ],
        ];
        $renderer = new CompositionRenderer();
        $context = new RenderContext(siteStyle: $site);
        $css = $renderer->renderDocument($doc, $context)->css;
        $this->assertStringContains(
            'color:#292A2B;font-family:"Open Sans",sans-serif;font-weight:500;text-decoration:none',
            $css,
            'Resolve per property against the heading role, falling back to default for a missing font.'
        );
        $this->assertStringContains('background:#DECAFE;position:relative;inline-size:45%;block-size:5px', $css, 'Apply rule settings.');
        $this->assertStringContains('margin-inline:-45% 0;inset-inline-end:7px', $css, 'The leading line preserves alignment.');
        $this->assertStringContains('margin-inline-end:-45%;inset-inline-start:7px', $css, 'The trailing line preserves alignment.');
        $this->assertStringContains('color:#119977;font-family:Garamond,serif', $css, 'Unspecified headings use h2.');
        $this->assertStringContains('font-family:Lato,sans-serif;font-weight:500', $css, 'Card titles use h3.');
        $this->assertStringContains('color:#a0b0c0;font-family:"Trebuchet MS",sans-serif;text-decoration:underline', $css, 'Body resolves independently.');
        $this->assertStringContains('li:not(:has(p))))::after{content:none}', $css, 'Rich text replaces inherited title ornaments.');

        $heading->typography->heading->decoration = 'default';
        $bullet = $renderer->render([$heading], $context)->css;
        $this->assertStringContains('position:static;inline-size:5px;block-size:0.45em;margin-inline:0 7px', $bullet, 'Bullet matches Studio.');
        $this->assertStringContains('[data-studio-part=heading]::after{content:none}', $bullet, 'Bullet replaces previous trailing rule.');
        $heading->typography->heading->decoration = 'none';
        $plain = $renderer->render([$heading])->css;
        $this->assertStringExcludes('::after{content:none}', $plain, 'Never reset unrelated host pseudo-elements.');
        $this->assertStringContains('font-weight:500', $renderer->renderDocument($doc)->css, 'Missing roles preserve literal choices.');
        $this->assertStringExcludes('#119977', $renderer->renderDocument($doc)->css, 'Site settings cannot leak between renders.');
    }

    public function testWebsiteSurfacesSpacingAndMotionHonorBlockOverrides(): void
    {
        $site = (object) [
            'spacing' => 23,
            'link' => '#110099',
            'button' => (object) [
                'background' => '#c9e28a', 'color' => '#080808', 'padding' => 14, 'align' => 'center',
                'radius' => 2, 'borderWidth' => 0, 'shadow' => 'strong', 'transform' => 'uppercase', 'letterSpacing' => 1.25,
            ],
            'card' => (object) [
                'padding' => 0, 'align' => 'end', 'color' => '#555555', 'borderColor' => '#00cc00', 'borderStyle' => 'dotted',
            ],
            'motion' => (object) ['duration' => 410, 'delay' => 150, 'direction' => 'left', 'distance' => 33],
        ];
        $action = self::node('cta', 'studio.core/call-to-action', ['appearance' => 'link']);
        $action->responsive = (object) ['appearance' => (object) ['medium' => 'secondary']];
        $card = self::node('card', 'studio.core/card', ['appearance' => 'elevated'], [$action]);
        $section = self::node('page', 'studio.core/section', ['design' => (object) ['animation' => 'slide']], [$card]);
        $section->motion = (object) ['delay' => 0];
        $renderer = new CompositionRenderer();
        $context = new RenderContext(siteStyle: $site);
        $css = $renderer->render([$section], $context)->css;
        $this->assertStringContains('[data-studio-layout]{display:grid;gap:23px}', $css, 'Website spacing applies.');
        $this->assertStringContains(':not([data-studio-padding]){padding:0px}', $css, 'Explicit zero survives.');
        $this->assertStringContains(':not([data-studio-align]){text-align:end}', $css, 'Card alignment respects local design.');
        $this->assertStringContains('color:#555555;border:1px dotted #00cc00', $css, 'Partial border defaults are deterministic.');
        $this->assertStringContains(':where(p,li,th,td,blockquote){color:#555555}', $css, 'Card text includes descendants.');
        $this->assertStringContains('[data-studio-part=action]:only-child{color:#110099}', $css, 'Link appearance uses the link palette.');
        $this->assertStringContains(
            'color:#080808;background:#c9e28a;padding:14px;border-radius:2px;border:0px solid currentColor;'
                . 'box-shadow:0 10px 32px #0005;text-align:center;text-transform:uppercase;letter-spacing:1.25px',
            $css,
            'The responsive button receives its own surface.'
        );
        $this->assertSame(1, substr_count($css, 'background:#c9e28a'), 'Button styles never apply to link appearances.');
        $this->assertStringContains('transform:translateX(33px)', $css, 'Inherit the configured motion direction and distance.');
        $this->assertStringContains('410ms ease-out 0ms backwards', $css, 'Only local timing replaces the corresponding default.');
        $section->responsive = (object) [
            'spacing' => (object) ['medium' => 'comfortable'],
            'alignment' => (object) ['medium' => 'center'],
        ];
        $responsive = $renderer->render([$section], $context)->css;
        $this->assertSame(
            2,
            substr_count($responsive, 'gap:23px;align-items:stretch;justify-items:stretch'),
            'Both surrounding viewports inherit the site gap and stretch section children.'
        );
        $this->assertStringContains(
            'gap:1rem;align-items:center;justify-items:center}}@media (width>=75rem)',
            $responsive,
            'The tablet override centers section children inline and explicitly requests comfortable spacing.'
        );
        $section->properties->spacing = 'compact';
        $this->assertStringExcludes('gap:23px', $renderer->render([$section], $context)->css, 'Local spacing wins.');
        $minimal = $renderer->render([$section], new RenderContext(visualStyles: false, siteStyle: $site))->css;
        $this->assertStringExcludes('background:#c9e28a', $minimal, 'Disabling visual styles suppresses the website profile.');
    }

    public function testWebsiteInputsCannotInjectCssOrMaskValidChoices(): void
    {
        $bad = 'red;}</style><script>inject</script>';
        $surface = (object) array_fill_keys([
            'color', 'background', 'padding', 'radius', 'borderStyle', 'borderWidth', 'borderColor',
            'align', 'transform', 'letterSpacing', 'shadow',
        ], $bad);
        $site = (object) [
            'button' => $surface, 'card' => $surface, 'link' => $bad, 'spacing' => $bad,
            'motion' => (object) ['easing' => $bad],
            'typography' => (object) ['h2' => (object) [
                'default' => (object) ['color' => $bad, 'font' => $bad, 'decoration' => $bad],
                'ruleWidth' => $bad, 'ruleColor' => $bad, 'ruleLength' => 101, 'ruleGap' => -1,
            ]],
        ];
        $node = self::node('bad', 'studio.core/heading', ['design' => (object) ['animation' => 'scale']]);
        $node->typography = (object) ['heading' => (object) [
            'font' => 'default', 'color' => 'secondary', 'weight' => 'bold', 'decoration' => 'line',
        ]];
        $renderer = new CompositionRenderer();
        $context = new RenderContext(siteStyle: $site);
        $css = $renderer->render([
            $node, self::node('card', 'studio.core/card'), self::node('cta', 'studio.core/call-to-action'),
            self::node('link', 'studio.core/call-to-action', ['appearance' => 'link']),
        ], $context)->css;
        $this->assertStringExcludes('inject', $css, 'Website data cannot escape into CSS.');
        $this->assertStringContains('font-weight:700;text-decoration:none', $css, 'Malformed site roles cannot mask valid settings.');
        $this->assertStringContains('background:currentColor;position:relative;inline-size:100%;block-size:2px', $css, 'Safe rule fallback.');
        $node->typography->heading->decoration = 'tertiary';
        $this->assertStringExcludes('inject', $renderer->render([$node], $context)->css, 'Site decorations require a trusted value.');
        $node->typography->heading->color = 'secondary;}</style>';
        $this->assertStringExcludes('[data-studio-part=heading]{font-weight:700', $renderer->render([$node], $context)->css, 'Match exact role names.');
    }

    public function testPageTypographyCascadesPerPropertyWithoutChangingBindingsOrNodes(): void
    {
        $action = self::node('cta', 'studio.core/call-to-action', ['appearance' => 'link']);
        $card = self::node('card', 'studio.core/card', [], [$action]);
        $card->typography = (object) [
            'heading' => (object) ['weight' => 'regular'],
            'body' => (object) ['color' => '#020304', 'decoration' => 'none'],
        ];
        $document = (object) [
            'roots' => [self::node('section', 'studio.core/section', [], [$card])],
            'typography' => (object) [
                'heading' => (object) ['color' => '#102030', 'font' => 'serif', 'weight' => 'bold'],
                'body' => (object) ['color' => '#405060', 'style' => 'italic', 'decoration' => 'underline'],
            ],
        ];
        $before = json_encode($document, JSON_THROW_ON_ERROR);
        $renderer = new CompositionRenderer();
        $context = new RenderContext(
            resolveBinding: static fn (\stdClass $node, string $port): mixed => match ($port) {
                'title' => 'From the host',
                'label' => 'Open & read',
                default => null,
            },
            visualStyles: true,
        );
        $page = $renderer->renderDocument($document, $context);
        $this->assertStringContains('From the host', $page->html, 'Page styles do not replace a dynamic heading.');
        $this->assertStringContains('Open &amp; read', $page->html, 'Nested actions still resolve through the host.');
        $this->assertStringContains(
            'article>[data-studio-part=heading]{color:#102030;font-family:Georgia,serif;font-weight:400}',
            $page->css,
            'The heading keeps its page colour and font when the card overrides only its weight.',
        );
        $this->assertStringContains('color:#020304;font-style:italic;text-decoration:none', $page->css, 'Only selected body settings change.');
        $this->assertStringContains(
            '[data-studio-part=action]:only-child{color:#405060;font-style:italic;text-decoration:underline}',
            $page->css,
            'The nested action inherits page defaults independently of the parent card.',
        );
        $this->assertSame($before, json_encode($document, JSON_THROW_ON_ERROR), 'No inherited values are materialized on nodes.');
        $this->assertStringContains('#102030', $renderer->renderDocument($document)->css, 'Page typography applies by default.');
        $minimal = $renderer->renderDocument($document, new RenderContext(visualStyles: false));
        $this->assertStringExcludes('#102030', $minimal->css, 'Disabling visual styles omits page typography.');
        $this->assertStringExcludes('#102030', $renderer->render($document->roots, $context)->css, 'Defaults never leak into another render.');
        unset($card->typography);
        $reset = $renderer->renderDocument($document, $context);
        $this->assertStringContains('color:#102030;font-family:Georgia,serif;font-weight:700', $reset->css, 'Reset restores page choices.');
        unset($document->typography);
        $this->assertStringExcludes('font-family:Georgia', $renderer->renderDocument($document, $context)->css, 'Resetting the page leaves theme styling.');
    }

    public function testInvalidTypographyLayersFailIndependently(): void
    {
        $node = self::node('heading', 'studio.core/heading');
        $document = (object) [
            'roots' => [$node],
            'typography' => (object) ['heading' => (object) ['color' => '#123abc', 'style' => 'italic']],
        ];
        $renderer = new CompositionRenderer();
        $context = new RenderContext(visualStyles: true);
        $node->typography = (object) ['heading' => (object) ['font' => 'url(x)', 'style' => 'normal']];
        $fallback = $renderer->renderDocument($document, $context);
        $this->assertStringContains('color:#123abc;font-style:italic', $fallback->css, 'Invalid local choices leave the page intact.');
        $this->assertStringExcludes('url(x)', $fallback->css, 'Only trusted font names reach CSS.');
        $node->typography = (object) ['heading' => (object) ['decoration' => 'overline']];
        $document->typography->body = (object) ['color' => '#ffffff;}</style>'];
        $local = $renderer->renderDocument($document, $context);
        $this->assertStringContains('[data-studio-part=heading]{text-decoration:overline}', $local->css, 'An invalid page cannot hide local choices.');
        $this->assertStringExcludes('#123abc', $local->css, 'A malformed body invalidates the entire page layer.');
        $this->assertStringExcludes('</style>', $local->css, 'Stored colour data cannot escape into markup.');
    }

    public function testBadgeTonesControlOutlineAndSoftTextWithoutLeakingUntrustedNames(): void
    {
        $roots = [
            self::node('urgent', 'studio.core/badge', ['appearance' => 'outline', 'tone' => 'warning']),
            self::node('okay', 'studio.core/badge', ['appearance' => 'soft', 'tone' => 'success']),
            self::node('unknown', 'studio.core/badge', ['appearance' => 'outline', 'tone' => 'name);color:red']),
            self::node('plain', 'studio.core/label', ['tone' => 'warning']),
        ];
        $css = (new CompositionRenderer())->render($roots, new RenderContext(visualStyles: true))->css;
        $this->assertStringContains('background:transparent;color:var(--studio-badge-warning,#965400)', $css, 'Outlined text follows its tone.');
        $this->assertStringContains('15%,transparent);color:var(--studio-badge-success,#11754b)', $css, 'Soft text follows its tone.');
        $this->assertStringContains('color:var(--studio-badge-neutral,#475569)', $css, 'Unknown tones inherit the neutral palette.');
        $this->assertStringExcludes('name);color:red', $css, 'Untrusted names cannot enter custom properties.');
        $this->assertStringContains('color:inherit;border:0;border-inline-start:.2em solid #965400', $css, 'Label styling is unchanged.');
    }

    public function testColumnPlansStayScopedAcrossNestedRowsAndBreakpoints(): void
    {
        $stack = static fn (string $id): \stdClass => self::node($id, 'studio.core/stack');
        $inner = self::node('inner', 'studio.core/columns', ['columns' => 3], [$stack('a'), $stack('b'), $stack('c')]);
        $inner->tracks = (object) ['expanded' => (object) ['widths' => [1, -240, 1]]];
        $left = self::node('left', 'studio.core/stack', [], [self::node('top', 'studio.core/heading'), $inner]);
        $outer = self::node('outer', 'studio.core/columns', ['columns' => 1], [$left, $stack('right')]);
        $outer->responsive = (object) ['columns' => (object) ['medium' => 2, 'expanded' => 2]];
        $outer->tracks = (object) [
            'compact' => (object) ['widths' => [1], 'reverse' => true],
            'expanded' => (object) ['widths' => [2, 1]],
        ];
        $renderer = new CompositionRenderer();
        $css = $renderer->render([$outer])->css;
        $selector = '[data-studio-scope=s6f75746572]>[data-studio-layout=columns]';
        $this->assertStringContains($selector . '>:nth-child(2){order:-2}', $css, 'Reverse only on compact.');
        $this->assertStringContains($selector . '>:nth-child(2){order:0}', $css, 'Larger screens restore source order.');
        $this->assertStringContains($selector . '{grid-template-columns:minmax(0,2fr) minmax(0,1fr)}', $css, 'Two thirds and one third.');
        $this->assertStringContains('minmax(0,1fr) min(240px,80%) minmax(0,1fr)', $css, 'The fixed cell fits its nested row.');
        $outer->tracks->expanded->widths = [1, '2fr;display:none'];
        $this->assertThrows(
            static fn () => $renderer->render([$outer]),
            RenderException::class,
            'Only bounded integers may enter the grid template.',
        );
    }

    public function testScrollEffectsUseBoundedDataAndKeepMalformedDraftsReadable(): void
    {
        $node = self::node('hero', 'studio.core/heading', ['design' => (object) ['animation' => 'parallax']]);
        $stops = [(object) ['position' => 0, 'value' => 10], (object) ['position' => 100, 'value' => 100]];
        $node->motion = (object) ['parallax' => (object) [
            'opacity' => $stops, 'scale' => $stops, 'origin' => 'bottom left', 'zIndex' => true,
            'target' => 'parent', 'start' => (object) ['vh' => 55, 'percent' => 50], 'breakpoint' => 768,
        ]];
        $renderer = new CompositionRenderer();
        $result = $renderer->render([$node]);
        $this->assertSame(['parallax'], $result->enhancementNames(), 'Scroll effects load the published enhancement.');
        $this->assertStringContains('data-studio-parallax="{&quot;parallax&quot;:{&quot;scale&quot;', $result->html, 'Typed attribute.');
        $this->assertStringContains('&quot;vh&quot;:55,&quot;percent&quot;:50', $result->html, 'Mixed offsets survive.');
        $this->assertStringExcludes('animation-timeline:view()', $result->css, 'No competing CSS timeline.');
        $stops[1]->position = 0;
        $invalid = $renderer->render([$node]);
        $this->assertSame([], $invalid->enhancementNames(), 'Repeated positions are invalid.');
        $this->assertStringExcludes('data-studio-parallax', $invalid->html, 'A malformed effect cannot activate.');
    }

    public function testVisualStylesRejectInvalidParametersAndRespectReducedMotion(): void
    {
        $node = self::node('intro', 'studio.core/heading', ['design' => (object) ['animation' => 'slide']]);
        $node->motion = (object) ['duration' => 725, 'delay' => 300, 'direction' => 'right', 'distance' => 60, 'easing' => 'ease-in'];
        $renderer = new CompositionRenderer();
        $context = new RenderContext(visualStyles: true);
        $result = $renderer->render([$node], $context);
        $this->assertSame(['motion'], $result->enhancementNames(), 'The existing motion enhancement is retained.');
        $this->assertStringContains(
            '@media (prefers-reduced-motion:no-preference){@keyframes studio-s696e74726f{from{opacity:0;transform:translateX(-60px)}}',
            $result->css,
            'The requested direction and distance apply only when motion is welcome.',
        );
        $this->assertStringContains('725ms ease-in 300ms backwards', $result->css, 'Timing uses the supplied bounded values.');
        foreach (
            [
                ['duration' => 99], ['duration' => 5001], ['delay' => -1], ['delay' => null],
                ['distance' => 0], ['distance' => 151], ['distance' => 1.5], ['direction' => 'diagonal'],
                ['easing' => 'ease;}</style>'], ['css' => 'position:absolute'],
            ] as $invalid
        ) {
            $node->motion = (object) $invalid;
            $css = $renderer->render([$node], $context)->css;
            $this->assertStringExcludes('@keyframes studio-s696e74726f', $css, 'Invalid parameters suppress custom keyframes.');
            $this->assertStringExcludes('</style>', $css, 'Stored values cannot escape the CSS vocabulary.');
        }
        $node->properties = (object) ['design' => (object) ['animation' => 'parallax']];
        $node->motion = (object) ['direction' => 'down', 'distance' => 20];
        $parallax = $renderer->render([$node], $context)->css;
        $this->assertStringContains('25%{transform:translateY(-20px)}75%{transform:translateY(20px)}', $parallax, 'Timed replay starts and ends at rest.');
        $this->assertStringContains('900ms ease-in-out', $parallax, 'Replay has a smooth timed fallback.');
        $this->assertStringContains('animation-name:studio-s696e74726f-scroll', $parallax, 'Scroll motion uses independent keyframes.');
        $this->assertStringContains('from{transform:translateY(-20px)}to{transform:translateY(20px)}', $parallax, 'Parallax follows direction.');
        $this->assertStringContains('animation-timeline:view()', $parallax, 'Scroll progress drives parallax where supported.');
    }

    public function testVisualCardIconAndImageRetainMarkersAndRejectUnsafeMedia(): void
    {
        $icon = self::node('icon', 'studio.core/icon', ['name' => 'card-cube', 'decorative' => true]);
        $button = self::node('button', 'studio.core/call-to-action', [], [], ['label' => 'Explore']);
        $reference = (object) [
            'assetId' => 'a',
            'kind' => 'media-reference',
            'focalPoint' => (object) ['x' => 0.23456, 'y' => 1],
            'renditionIntent' => (object) ['fit' => 'contain'],
        ];
        $card = self::node('card', 'studio.core/card', ['appearance' => 'elevated'], [$icon, $button], ['media' => $reference]);
        $markers = [];
        foreach (['card', 'icon', 'button'] as $index => $id) {
            $markers['studio.preview/node/' . str_repeat('a', 64) . '/' . $index] = $id;
        }
        $renderer = new CompositionRenderer();
        $result = $renderer->render([$card], new RenderContext(
            resolveMedia: static fn (): ResolvedMedia => new ResolvedMedia('/photo.png', 'Photo', '<Caption>'),
            previewMarkerMap: $markers,
            visualStyles: true,
        ));
        $this->assertSame(3, substr_count($result->html, 'data-studio-preview-marker='), 'Each node keeps its own marker.');
        $this->assertSame(1, substr_count($result->html, 'data-studio-node="icon"'), 'The icon is rendered once.');
        $this->assertStringContains('<svg width="2em"', $result->html, 'Library names select trusted SVG artwork.');
        $this->assertStringContains('</svg></span></div><figure><img', $result->html, 'The decorative icon precedes the image.');
        $this->assertStringContains('<figcaption>&lt;Caption&gt;</figcaption>', $result->html, 'Media captions are escaped.');
        $this->assertStringContains('Explore', $result->html, 'The card action survives icon promotion.');
        $this->assertStringContains('object-fit:contain;object-position:23.46% 100%', $result->css, 'Focal point and fit reach the image.');
        $this->assertStringContains('box-shadow:var(--studio-card-shadow', $result->css, 'Elevated cards visibly cast a shadow.');
        $icon->properties = (object) ['name' => 'card-cube"><script>', 'decorative' => true];
        $blocked = $renderer->render([$card], new RenderContext(
            resolveMedia: static fn (): ResolvedMedia => new ResolvedMedia('javascript:invalid', ''),
            visualStyles: true,
        ));
        $this->assertStringExcludes('<svg', $blocked->html, 'Unknown icons cannot become markup.');
        $this->assertStringExcludes('<img', $blocked->html, 'The media URL allowlist still applies.');
        $this->assertStringExcludes('object-position:', $blocked->css, 'Refused images create no frame CSS.');
    }

    public function testVisualStylesFollowViewportAndAdmittedGalleryIndexes(): void
    {
        $columns = self::node('cols', 'studio.core/columns', ['columns' => 4, 'spacing' => 'compact']);
        $columns->responsive = (object) [
            'columns' => (object) ['compact' => 1, 'medium' => 2, 'expanded' => 4],
            'spacing' => (object) ['medium' => 'spacious'],
        ];
        $reference = (object) ['kind' => 'media-reference', 'assetId' => 'good', 'focalPoint' => (object) ['x' => -1, 'y' => 'bad']];
        $image = self::node('image', 'studio.core/image', ['fit' => 'contain'], [], ['asset' => $reference]);
        $image->responsive = (object) ['fit' => (object) ['medium' => 'scale-down']];
        $gallery = self::node('photos', 'studio.core/gallery', ['lightbox' => true], [], [
            'items' => [(object) ['kind' => 'media-reference', 'assetId' => 'missing'], $reference],
        ]);
        $gallery->responsive = $columns->responsive;
        $result = (new CompositionRenderer())->render([$columns, $image, $gallery], new RenderContext(
            resolveMedia: static fn (\stdClass $ref): ?ResolvedMedia => $ref->assetId === 'good'
                ? new ResolvedMedia('/photo.png', 'Photo') : null,
            visualStyles: true,
        ));
        foreach (
            [
                '--studio-columns-compact:1;--studio-columns-medium:2;--studio-columns-expanded:4',
                '>[data-studio-layout]{gap:2rem}}@media (width>=75rem)',
                'object-fit:scale-down;object-position:50% 50%',
                '[data-studio-gallery] [data-studio-slide="0"]>a>img',
                '--studio-gallery-columns:1}@media (width>=48rem)',
            ] as $fragment
        ) {
            $this->assertStringContains($fragment, $result->css, 'Responsive controls emit scoped, effective styles.');
        }
    }

    public function testVisualDisclosureGroupsAndLineNumbersStayLocal(): void
    {
        $items = [self::node('first', 'studio.core/accordion-item'), self::node('second', 'studio.core/accordion-item')];
        $group = self::node('faq', 'studio.core/accordion', [], $items);
        $code = self::node('example', 'studio.core/code', ['show-line-numbers' => true], [], ['source' => "one\r\n<script>"]);
        $context = new RenderContext(visualStyles: true);
        $renderer = new CompositionRenderer();
        $result = $renderer->render([$group, $code], $context);
        $this->assertSame(2, substr_count($result->html, '<details name="studio-s666171"'), 'Only accordion siblings share a group.');
        $this->assertStringContains('<span data-studio-line="2">&lt;script&gt;</span>', $result->html, 'Line numbers preserve escaping.');
        $code->properties->{'show-line-numbers'} = false;
        $this->assertStringExcludes('data-studio-line', $renderer->render([$code], $context)->html, 'Plain source stays plain.');
        $code->responsive = (object) ['show-line-numbers' => (object) ['medium' => true]];
        $tablet = $renderer->render([$code], $context);
        $this->assertStringContains('<span data-studio-line="2">&lt;script&gt;</span>', $tablet->html, 'Escape each line.');
        $this->assertSame(2, substr_count($tablet->css, 'span:before{content:none}'), 'Only tablet shows line numbers.');
        $this->assertStringContains('span:before{content:attr(data-studio-line)', $tablet->css, 'Number the tablet view.');
        $code->properties->{'show-line-numbers'} = true;
        $code->responsive->{'show-line-numbers'}->medium = false;
        $inverted = $renderer->render([$code], $context)->css;
        $this->assertSame(2, substr_count($inverted, 'span:before{content:attr(data-studio-line)'), 'Restore numbering.');
        $this->assertStringContains('span:before{content:none}}@media (width>=75rem)', $inverted, 'Suppress it on tablet.');
        $group->properties = (object) ['allow-multiple' => true];
        $this->assertStringExcludes('<details name=', $renderer->render([$group], $context)->html, 'Independent disclosures work without script.');
    }

    public function testRendersDeterministically(): void
    {
        $roots = [
            self::node('page', 'studio.core/section', [], [
                self::node('page-grid', 'studio.core/grid', ['columns' => 2], [
                    self::node('page-heading', 'studio.core/heading', ['level' => 2], [], ['text' => 'Title']),
                    self::node('page-action', 'studio.core/call-to-action', ['href' => 'https://example.test/'], [], ['label' => 'Go']),
                ]),
            ]),
        ];
        $first = (new CompositionRenderer())->render($roots);
        $second = (new CompositionRenderer())->render($roots);
        $this->assertSame($first->html, $second->html, 'Two renders must be byte-identical HTML.');
        $this->assertSame($first->css, $second->css, 'Two renders must be byte-identical CSS.');
    }

    /**
     * @param array<string, mixed> $properties
     * @param list<\stdClass> $children
     * @param array<string, mixed> $bindings static-value port bindings
     */
    private static function node(
        string $id,
        string $type,
        array $properties = [],
        array $children = [],
        array $bindings = []
    ): \stdClass {
        $slot = match ($type) {
            'studio.core/section', 'studio.core/accordion-item', 'studio.core/dialog',
            'studio.core/popover', 'studio.core/tab', 'studio.core/article',
            'studio.core/cover' => 'content',
            'studio.core/card' => 'actions',
            'studio.core/navigation-item' => 'children',
            default => 'items',
        };
        $boundPorts = new \stdClass();
        foreach ($bindings as $port => $value) {
            $boundPorts->{$port} = (object) [
                'source' => (object) ['kind' => 'static-value', 'value' => $value],
            ];
        }

        return (object) [
            'bindings' => $boundPorts,
            'id' => $id,
            'properties' => (object) $properties,
            'slots' => $children === [] ? new \stdClass() : (object) [$slot => $children],
            'type' => $type,
            'version' => '1.0.0',
        ];
    }
}
