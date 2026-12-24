# Host guide

This is the adoption path for a PHP application that wants Studio compositions on its pages. It
assumes no prior context: not with Studio, not with this repository. The rules it rests on are the
[charter](../CHARTER.md) and the [host agreement](host-agreement.md); this guide is the practical
walk from `composer require` to a served page. A complete, runnable demonstration of everything
below lives in [`examples/minimal-host/`](../examples/minimal-host/README.md).

## The five-minute picture

**Studio designs it. Producer makes it real. Your application — the host — owns it.**

[Kumwe Studio](https://github.com/kumwe/studio) is a browser application where an author composes
typed, theme-bounded blocks. It hands your application canonical JSON — never markup, never
styles, never code. Producer is the PHP library that makes that JSON real on your server, and it
deliberately holds no authority of its own: no authentication, no database, no filesystem, no
network. Everything effectful crosses a small PHP interface that you implement.

Adopting Producer means three things:

- **You implement the port interfaces.** Producer's wire layer receives Studio's requests, proves
  them contract-shaped, and then hands every decision to your code through
  `Kumwe\Producer\Wire\Port\HostAdapterInterface`. Two members of that adapter are always
  consulted and always required: `AuthorizationInterface` (your allow/refuse decision, asked
  first, for every operation) and `MutationBoundaryInterface` (your host-atomic mutation, audit,
  and optional replay boundary). The artifact port (`ArtifactPortInterface`, your versioned persistence) is
  the one required operation port; the other eight ports — localization, media, model,
  permission, preview, recovery, resource, telemetry — are optional, and a request addressed to a
  port you return `null` for is refused as `unavailable`, never guessed at.
- **You embed the render result.** Rendering a published composition yields a
  `Kumwe\Producer\Render\RenderResult` with three members: `html` (a semantic, fully escaped
  fragment), `css` (static stylesheet text), and `enhancements` (the list of progressive-behavior
  requests, with `enhancementNames()` as its deduplicated summary). Producer never owns a page:
  your layout, navigation, language, and direction wrap the fragment, and your pipeline delivers
  the CSS — Producer never emits a `<style>` or `<script>` element.
- **You serve Studio's prebuilt assets.** The authoring application and the public enhancement
  runtime are prebuilt, versioned Studio release artifacts. You serve them as immutable static
  files under your own cache and Content-Security-Policy discipline; Producer pins which release
  they come from and never compiles, bundles, or generates JavaScript.

## Wiring the wire

Studio's client speaks a closed set of twenty-four operations, each addressed to a transport route
such as `artifact/load` or `media/list` (`Kumwe\Producer\Wire\OperationRegistry` holds the full
table). The host exposes **one HTTP endpoint** that receives those requests and drives each one
through `Kumwe\Producer\Wire\Dispatcher`:

1. The dispatcher resolves the route in the closed registry — an unknown route is a typed
   `invalid-request` refusal, never a passthrough.
2. `RequestEnvelope::parse()` proves the body is the pinned contract's request shape: size-bounded
   (1 MiB by default), valid UTF-8, well-formed JSON with duplicate members refused, envelope
   members matching the contract grammars, a supported wire version, a registered operation.
3. **Authorization comes first.** Your `AuthorizationInterface::authorize()` receives the resolved
   `Operation` and the full validated `RequestEnvelope` (the argument is part of the decision —
   authorization is item-scoped) and answers per call: `null` allows exactly this call, a
   `HostError` refuses it and is emitted verbatim. Producer never caches an allow, and if your
   implementation throws, the request fails closed as `internal`. Nothing later runs after a
   refusal.
4. Every mutation crosses your atomic boundary. An unkeyed mutation commits the port effect and
   audit together. For a keyed mutation, your boundary additionally namespaces Producer's digest
   with trusted actor/session identity, then either replays a completed logical outcome or invokes
   the port exactly once. Changed intent is refused.
5. The operation reaches your port implementation, which returns a
   `Kumwe\Producer\Wire\HostResult` or throws `Kumwe\Producer\Error\HostRefusal`.
6. `StrictResponder` turns the outcome into a `Kumwe\Producer\Wire\Response`: canonical JSON
   bytes plus a header list (`content-type: application/json`, `cache-control: no-store`,
   `x-content-type-options: nosniff`, `content-length`).

All of that is one call. The endpoint, framework-neutral:

```php
<?php

declare(strict_types=1);

use Kumwe\Producer\Wire\Dispatcher;

// Your framework routes e.g. POST /studio/port/{route} here, where {route}
// is the registry route ("artifact/load"). Authentication happened earlier,
// in your own middleware: the envelope never carries identity — the trusted
// transport attaches it, and your adapter carries it to your authorization.
$route = substr($path, strlen('/studio/port/'));
$body = (string) file_get_contents('php://input');

$dispatcher = new Dispatcher(new YourHostAdapter($authenticatedActor));
$response = $dispatcher->dispatch($route, $body);

foreach ($response->headers as $name => $value) {
    header($name . ': ' . $value);
}
$status = match ($response->refusalCategory) {
    null => 200,
    'unauthenticated' => 401,
    'forbidden' => 403,
    'not-found' => 404,
    'conflict' => 409,
    'limit-exceeded' => 413,
    'validation-failed', 'invalid-request', 'incompatible' => 422,
    'rate-limited' => 429,
    'unavailable' => 503,
    default => 500,
};
http_response_code($status); // host transport policy; no JSON parsing or text matching
echo $response->body;
```

`YourHostAdapter` is your implementation of `HostAdapterInterface` — the runnable
[minimal host](../examples/minimal-host/README.md) shows a complete in-memory one. Two dispatcher
knobs exist and both default sensibly: a `StrictResponder` instance and `maximumBodyBytes`
(default `RequestEnvelope::DEFAULT_MAXIMUM_BODY_BYTES`, 1 MiB; raise it explicitly if your
artifacts are larger).

`Response` carries no HTTP status on purpose: status remains host transport policy. Its nullable
`refusalCategory` is the stable typed signal for that policy, so the transport never parses or
remaps canonical JSON. The derived `refusal` flag remains a convenient shape discriminator.

### What each refusal means to an operator

Every refusal is a canonical host-error document: a `category` from the closed twelve-category
taxonomy, a `message` that is a catalog key plus a bounded pre-written fallback (never echoed
request data, never host internals), a `retryable` flag, and bounded structured `diagnostics`.
Match on the category and the stable message key — never on message text.

| Category | What it tells an operator |
| --- | --- |
| `invalid-request` | The request breaks the contract: malformed envelope, unknown route or operation, a misused member, a key reused with changed intent. Fix the caller; retrying changes nothing. |
| `unauthenticated` | Your authorization found no usable identity on the transport. |
| `forbidden` | Your authorization refused this actor this operation on this item. |
| `not-found` | Your port could not find the addressed resource. |
| `conflict` | Current host state conflicts with the request. An optimistic artifact conflict carries the safe current `revision`; contention and authority conflicts may omit it. |
| `validation-failed` | The argument fit the wire shape but your port refused its semantics. |
| `incompatible` | The envelope names a wire `protocolVersion` this pin does not speak; the pins have drifted. Fix the pins, not the request. |
| `limit-exceeded` | The body exceeded the configured byte bound. |
| `rate-limited` | Your throttling refused the request. Always retryable; may carry `retryAfterMilliseconds`. |
| `unavailable` | A port this host does not provide (`retryable` false), or your outage (`retryable` only when you declare it transient). |
| `cancelled` | The host recorded this operation as cancelled. |
| `internal` | Fail-closed mapping of any unclassified host fault. The body discloses nothing; correlate with your own logs. |

Refusals Producer raises itself carry `kumwe.producer/…` message keys (for example
`kumwe.producer/unknown-operation`, `kumwe.producer/protocol-version-unsupported`,
`kumwe.producer/idempotent-intent-changed`); refusals your host raises carry your keys and pass
through verbatim.

### The atomic mutation rule

`MutationBoundaryInterface::execute()` is deliberately one operation rather than separate lookup,
mutation, audit, and record calls. A production implementation begins its authoritative
transaction before invoking the supplied callback. It commits the effect and audit together for
every mutation; a null scope and intent mean the mutation is unkeyed and no replay row is created.

For a keyed mutation, claim the complete trusted actor/session/resource/operation/key scope inside
that same transaction and invoke the callback at most once. The host owns the durable format. It
may encrypt the logical outcome, store a redacted projection, or store a handle to protected
material, then integrity-check and deterministically rehydrate the exact `HostResult` or
`HostError` on replay. Never persist a plaintext upload token merely because the fresh result
contains one. `HostResult::fromCanonicalBytes()` and `HostError::fromCanonicalBytes()` are
available when canonical logical bytes are the host's chosen protected representation; Producer
does not require that representation.

An ordinary thrown `HostRefusal` or any other failure rolls the entire transaction back. A host
port may throw `HostRefusal(..., commitsState: true)` only when a safe failed lifecycle and its
audit must commit and replay together; the boundary receives that typed `HostError` as the logical
callback result. Producer releases no outcome until `execute()` returns a `MutationOutcome` after
commit, and proves keyed intent equality before responding.

## Rendering published pages

A published composition is canonical JSON your application stored through the artifact port.
Realizing it is a pure, deterministic transformation — same composition, same theme, same Producer
release, identical output bytes:

```php
<?php

declare(strict_types=1);

use Kumwe\Producer\Canonical\CanonicalJson;
use Kumwe\Producer\Render\BlockCoordinate;
use Kumwe\Producer\Render\BlockRendererRegistry;
use Kumwe\Producer\Render\CompositionRenderer;
use Kumwe\Producer\Render\RenderContext;
use Kumwe\Producer\Render\RenderPolicy;

$document = CanonicalJson::decode($storedCompositionJson); // keeps {} and [] distinct
$registry = BlockRendererRegistry::withCoreCatalog();       // draft implementations, no invented revisions
foreach ($verifiedBlockLocks as $lock) {                    // host verified owner/definition/integrity first
    $implementation = $registry->draftRendererFor($lock->type, $lock->version)
        ?? $yourTrustedExtensionRenderers->forLock($lock);
    if ($implementation === null) {
        throw new RuntimeException('No trusted implementation exists for the published block lock.');
    }
    $registry->register(
        new BlockCoordinate($lock->type, $lock->version, $lock->revision),
        $implementation,
    );
}
$renderer = new CompositionRenderer($registry);
$result = $renderer->renderDocument(
    $document,
    new RenderContext(policy: RenderPolicy::RequireRegistered),
);

$result->html;               // semantic, fully escaped fragment — embed in your template
$result->css;                // static stylesheet text — deliver through your pipeline
$result->enhancementNames(); // e.g. ['notice', 'chart'] — the runtime need signal
```

Always decode with `CanonicalJson::decode()`: it preserves the `{}`-versus-`[]` distinction the
renderer relies on (objects decode to `stdClass`, arrays to lists).

`RenderContext` is where the host injects rendering authority, and every member fails closed when
absent:

- `resolveBinding` — a `callable(\stdClass $node, string $port): mixed` resolving a node's port
  value from your data. Return `BindingResolution::available($value)`, `::hidden()`, or
  `::unavailable()` when null, hidden, and unavailable must remain distinct. A raw return is
  normalized to available. Without the callback, only `static-value` bindings stored on the node
  resolve.
- `resolveMedia` — a `callable(\stdClass $reference): ?ResolvedMedia` resolving a media reference
  through your media service. Without it, every media block renders its unavailable fallback.
  Whatever URL you resolve is still vetted against the closed allowlist before it reaches a page.
- `allowBlobMedia` — default `false`; only an explicit `true` lets vetted `blob:` URLs through.
- `scopedStyles` — per-node structured style intent, keyed by node id, compiled through the closed
  scoped-CSS vocabulary (`Kumwe\Producer\Css\ScopedStylesheet::compile()`).
- `previewMarkerMap` — an optional exact marker-to-node inventory for authoring preview. Producer
  admits only the pinned marker grammar, emits only `data-studio-preview-marker` on its fixed
  wrapper, and refuses missing, duplicate, extra, or mismatched markers. Public rendering passes
  null and emits none.
- `policy` — `Fallback` for draft/preview; `RequireRegistered` for published output. Strict policy
  derives each node's type/version/revision from `dependencyLock` and refuses an absent,
  ambiguous, or unregistered coordinate before returning markup.
- `visualStyles` defaults to `true` to match the pinned Studio renderer. The same setting
  must be used for preview, public rendering and standalone base stylesheets.

In draft/preview fallback policy, an unresolved block renders the bounded, labeled semantic
fallback (`Unsupported Studio block …`) and everything else still works. Published rendering is
different by design: the trusted host explicitly registers each exact `BlockCoordinate`, after its
own owner, signature, definition, and integrity checks, and strict policy fails closed if any lock
does not resolve. Renderer implementations never self-declare or widen their authority.

### Using Studio visual styles

Since 0.10.0, Producer uses the visual profile by default. Hosts can pass `visualStyles: false` to
`RenderContext` and `BaseStylesheet::css()` to disable the profile during rollout. Keep your binding and media callbacks,
dependency checks and publication policy. Include this choice in rendered-page and asset cache
keys. Deliver the new `RenderResult::css` bytes with their own integrity hash. Hosts that supply
the base sheet separately can call `BaseStylesheet::css(visualStyles: true)`.

This enables viewport-specific layout and image fit, focal points, card surfaces, captions,
decorative library icons, text styling and motion. A card's leading decorative icon stays an
independent child in the actions slot, with its own identity, binding and preview marker.
Only fixed library paths become SVG. A denied media URL produces no image framing styles.

Use `renderDocument()` to include page defaults from `BlueprintDocument.typography`.
Both the page and individual blocks accept `typography.heading` and `typography.body`.
For each part, a local colour, font, weight, style or decoration overrides just that page
choice. A card with a local weight still inherits the page's heading font. Clearing a local
choice restores the page setting. Clearing both leaves the host theme in control.
The renderer validates each layer independently and leaves nodes, bindings and Entry values
untouched. Calling `render()` with just the roots cannot supply page defaults.

For website defaults, validate the saved profile with
`StudioDocumentSchemaRegistry::fromVendoredCorpus()->validateDefinition('theme', 'siteStyle', $style)`
and check `valid()` before passing `siteStyle: $style` to `RenderContext`. Use the same approved
revision for each page and shared region in preview and delivery. Include the revision in cache keys.
The host still controls saving, resolving shared blocks, website-wide CSS and page structure.

For blocks, Producer applies website spacing, card and button surfaces, link colours and motion
defaults. Heading and body choices can refer to the `default`, `secondary` or `tertiary` site role.
A missing colour, font or decoration falls back to that level's default. Line and bullet decorations
use the site's rule settings. Hosts can share the exact font allowlist through `RenderState::FONT_STACKS`
and use `Properties::surfaceDeclarations($surface)` with their own trusted selectors.

The animation kind remains in `properties.design.animation`. Optional `motion` settings control direction,
distance (1–150 px), duration (100–5000 ms), delay (0–5000 ms) and easing. Scroll-driven
parallax uses direction and distance until the author defines individual tracks. The
`motion.parallax` object can combine horizontal and vertical movement, rotation, scale, opacity
and blur. Each track has two to twelve stops with strictly increasing positions from 0 to 100.
Serve the pinned enhancement runtime when the result requests `parallax`. It evaluates those
stops on scroll, preserves the original content for reduced motion and restores it for print.
For a script-free preview, the parent can use `createStudioParallax` from the matching web
renderer and pass the visible pane's coordinates in the frame's CSS pixels.

The Studio `0.1.0-beta.27` schemas admit bounded `typography`, `motion` and `tracks` values.
Keep validating incoming documents against the pinned schema. Before enabling these controls
in a hosted session, update authoring assets and verify that the host can round-trip each
field through save, reload, preview and publication.
Use `studio.renderer/page-typography` and `studio.renderer/typography` at version `1.0.0` for
page defaults and local text styles. Advertise `studio.renderer/motion` at `1.0.0` for basic
animation or `1.1.0` for the full scroll controls.

Advertise `studio.renderer/tracks` at `1.0.0` for responsive column widths and order. For example,
`tracks.expanded.widths` of `[2, 1]` divides two desktop columns into thirds. A negative value
selects a fixed pixel width with a limit for narrow containers. A stack inside a column can
hold additional rows, each with its own plan. Visual reversal preserves the source reading order.

### Embedding with Twig

Producer ships **no** template engine and no Twig dependency — the charter forbids runtime
dependencies. If your application already uses Twig, the bridge is a ~15-line extension you copy
into your own codebase, where Twig remains your dependency:

```php
<?php

declare(strict_types=1);

use Kumwe\Producer\Canonical\CanonicalJson;
use Kumwe\Producer\Render\CompositionRenderer;
use Twig\Extension\AbstractExtension;
use Twig\Markup;
use Twig\TwigFunction;

final class StudioCompositionExtension extends AbstractExtension
{
    public function __construct(private readonly CompositionRenderer $renderer)
    {
    }

    public function getFunctions(): array
    {
        return [new TwigFunction('studio_composition', function (string $json): array {
            $result = $this->renderer->renderDocument(CanonicalJson::decode($json));

            return [
                'html' => new Markup($result->html, 'UTF-8'),
                'css' => $result->css,
                'needs_runtime' => $result->enhancementNames() !== [],
            ];
        })];
    }
}
```

`Markup` marks the fragment as already-escaped for Twig's autoescaping — which is true: every
stored value passed through Producer's single escaping path. A template then embeds it inside your
own layout:

```twig
{% set page = studio_composition(composition_json) %}
<link rel="stylesheet" href="{{ composition_css_url }}">
{{ page.html }}
{% if page.needs_runtime %}
  <script src="{{ studio_runtime_url }}" defer></script>
{% endif %}
```

The same shape works in any engine — the extension above is ordinary host code calling the same
three-member result.

### Caching the stylesheet

Two static pieces make up a page's CSS, and neither needs per-request computation:

- **Per theme:** `Kumwe\Producer\Css\ThemeStylesheet::compile($tokens)` turns a theme's design
  tokens into a sorted `--studio-*` custom-property block, and
  `ThemeStylesheet::document($tokens)` appends the static base stylesheet (the layout vocabulary
  and the `prefers-reduced-motion` overrides from `BaseStylesheet::css()`). Build it once when a
  theme is published and cache it under the theme's revision.
- **Per composition:** `RenderResult->css` carries the base stylesheet plus the per-node scoped
  rules this composition implies (responsive column variables, cover overlays, host style
  intent). It is deterministic, so cache it keyed by the composition revision and the Producer
  release, and serve it as a static file — never inline it.

### The enhancement runtime signal

Published HTML works without JavaScript; that is a promise of the host agreement. Progressive
behavior (dismissable notices, tab activation, charts, slideshows) comes only from **Studio's
prebuilt, versioned enhancement runtime**, which blocks request through `data-*` attributes —
Producer never generates a script. `RenderResult->enhancements` records every request in document
order, and the include decision is one comparison:

```php
$needsRuntime = $result->enhancementNames() !== [];
```

When the list is empty, the page includes no script at all. When it is not, your template
references the runtime file you serve from your own static asset mount (see the CSP section
below). Which exact file that is comes from the Studio release named by the pin — you serve it,
you never build it.

## The security posture the host must keep

Producer's output is safe by construction; the host's job is to serve it without undoing that.

### Content-Security-Policy

The rendered fragment contains no inline script, no inline style attribute or element, and no
event-handler attributes — ever. URLs bound into pages pass a closed allowlist (site-relative
paths, fragments, and `https:` origins; `blob:` only under your explicit `allowBlobMedia`
authority, and never for SVG/HTML media types). So a published page holds under a strict policy
with no `unsafe-inline` anywhere:

```
Content-Security-Policy: default-src 'none'; base-uri 'none'; form-action 'self';
  frame-ancestors 'self'; img-src 'self' https:; media-src 'self' https:;
  script-src 'self'; style-src 'self'
```

- `style-src 'self'` works because you deliver the generated CSS as a file (or from your own
  nonce'd element — your pipeline, your choice). Producer never asks for inline style.
- `script-src 'self'` covers the one script a page may reference: Studio's prebuilt enhancement
  runtime, served from your own origin. Pages whose enhancement list is empty need no script
  source at all.
- Add `blob:` to `img-src`/`media-src` only if you deliberately enable `allowBlobMedia`.
- If your compositions bind media from a known CDN, narrow `https:` to that origin.

The **authoring mount** — the path where you serve Studio's prebuilt authoring application to your
editors — is a separate document with its own policy. Serve it as immutable, versioned static
files on its own route, behind your authentication, with a CSP scoped to that route; its exact
directives follow the Studio release you pin, not this guide. Keep the published-page policy
strict and separate: an editor capability must never widen what a public page may do.

### The never-list

Producer guarantees that **no stored markup, no stored style, and no stored script ever reaches
output**: every stored string crosses one escaping path, rich text renders only through the
validating portable grammar, structured styles compile only through a closed property and value
vocabulary, and raw HTML strings have no representation at all. The host must not undo this:

- Never post-process the rendered fragment — no HTML "sanitizer" that re-parses and re-serializes,
  no entity-decoding filter, no template `|raw`-style interpolation of stored values *next to* the
  fragment. The fragment is finished; wrapping it is embedding, rewriting it is a defect.
- Never rebuild the CSS from strings a user stored. Theme tokens and scoped styles go through
  Producer's compilers, which enforce the closed grammar; concatenating stored CSS text around
  them reintroduces exactly what the grammar removed.
- Never inject a script into the fragment, and never inline the enhancement runtime. Reference it
  as the static, versioned file from the pinned Studio release.
- Never serve wire responses under a widened content-type or without the headers `Response`
  carries: they exist so port responses (which can hold private resource data) are never sniffed
  or cached.

## Mounting the authoring surface

The editor a page hosts is Studio's prebuilt, versioned browser module — the same bytes for every
host, actor and resource. Producer never serves them, but it knows exactly which bytes the pin
names, so the `Kumwe\Producer\Deployment` layer does three things for the page that mounts an
editor: it locates the assets with their SRI values, it emits the inert per-mount deployment pair,
and it publishes the policies that page must carry.

### Locating the assets

Choose where the browser loads the pinned module from. The npm package layout is what a public
registry CDN exposes (`https://cdn.jsdelivr.net/npm/@kumwe/studio@<version>/dist/browser/…`) and
what a self-hosted package mirror preserves; the release-directory layout is the extracted governed
archive, or a package's `dist/browser` directory, served as static files:

```php
<?php

declare(strict_types=1);

use Kumwe\Producer\Deployment\StudioBrowserAssetLocator;

$locator = StudioBrowserAssetLocator::npmPackages('https://cdn.jsdelivr.net/npm');
// or: StudioBrowserAssetLocator::releaseDirectory('/immutable-studio');

$module = $locator->locate('browser-module');
echo $module->scriptElement();
// <script type="module" src="https://cdn.jsdelivr.net/npm/@kumwe/studio@0.1.0-beta.27/dist/browser/assets/studio-browser-….min.js"
//         integrity="sha256-…" crossorigin="anonymous"></script>
```

Every location carries the manifest SRI value, so a CDN or mirror that serves different bytes
fails in the browser instead of running. Plain HTTP is admitted only for loopback development
hosts; user information, queries, fragments, traversing segments and wildcards are refused. The
published-page enhancement runtime is located the same way (`locate('enhancement-runtime')`) and
renders as a deferred, integrity-checked classic script.

### Admitting host blocks inside core layouts

For a hosted section, stack, grid or columns that accepts host blocks, put `coreLayout` on
the target in the authoritative start snapshot. See the
[pinned example](../resources/studio-contract/testkit/fixtures/authoring-target.core-layout.example.json).
Declare every listed non-layout child as a required `block-definition` contribution on the same
target. Producer checks the document shape. Studio checks the dependency and lock agreement
when mounting, and the host must enforce its own permissions and slot policy when saving.

Set `coreLayout.includeProductionContent` to `true` to place ordinary Studio content next to
host fields. Keep `acceptedChildTypes` limited to host types and the four layout types. The
Studio catalog supplies its own production types, and each available block still needs a
session lock. Leave both content and presentation options disabled to preserve the original
layout revisions.
See [Studio ADR 0045](https://github.com/kumwe/studio/blob/bf5be4743bd05c705eb3a7b9deade7f15b63f682/docs/decisions/0045-mixed-layout-content.md).

Set `coreLayout.includeProductionPresentation` to `true` to use Studio's design controls and
animations on the layout blocks themselves. The option is independent of child admission.
With production content enabled, call `createCoreProductionPatterns(coreLayout)` and request
the exact returned starter versions as contribution dependencies. Studio registers these
built-ins upon mounting. Keep duplicate pattern payloads out of the deployment document.
See [Studio ADR 0046](https://github.com/kumwe/studio/blob/bf5be4743bd05c705eb3a7b9deade7f15b63f682/docs/decisions/0046-hosted-layout-presentation.md).

At build time, call `createCoreLayoutBlockDefinitions` from `@kumwe/studio-core@0.1.0-beta.27`
with those exact options, including the ordered renderer requirements. Store the resulting
definitions in the host catalog and lock their revisions in the session. Regenerate them
and migrate stored locks when the options change. Production `layout-*-r1` locks cannot
identify host-extended layouts. Before migrating, check for unsupported `design` properties
and incompatible production pattern locks as described in
[Studio ADR 0038](https://github.com/kumwe/studio/blob/bf5be4743bd05c705eb3a7b9deade7f15b63f682/docs/decisions/0038-host-extended-core-layout-revision.md).

### Emitting the deployment pair

PHP resolves one `studio-deployment` document per mount — the exact launch target, resource
context, resolved session (`studio-config`), exact operation URLs and the CSRF transport — from its
own authentication and policy, then hands it to the emitter:

```php
<?php

declare(strict_types=1);

use Kumwe\Producer\Deployment\StudioDeploymentEmitter;
use Kumwe\Producer\Schema\StudioContractResources;
use Kumwe\Producer\Schema\StudioDocumentSchemaRegistry;

$emitter = new StudioDeploymentEmitter(
    StudioDocumentSchemaRegistry::fromVendoredCorpus(),
    StudioContractResources::releaseRecord(),
);
$configuration->release = $emitter->releaseBinding();
echo $emitter->render('article-studio', 'article-studio-config', $configuration);
// <div id="article-studio" data-kumwe-studio="article-studio-config"></div>
// <script id="article-studio-config" type="application/json">{…}</script>
```

The emitter refuses, with a stable `DeploymentException` code, a document that is not a
deployment, binds another release, fails the pinned schema, exceeds the browser bound, selects
another target, or — when hosted — whose launch and session contexts disagree, whose protocol is
not advertised, or whose operation map does not equal the advertised operations. `document()`
returns only the escaped JSON for a host that renders the target element itself. The block is
data read through `textContent`; it needs no script nonce, and the module (loaded once through the
script element above) mounts every `[data-kumwe-studio]` target after it loads.

### The policies the page carries

`StudioContentSecurityPolicy::authoring($styleNonce, [$module->origin()])` is the manifest's
authoring policy with a fresh per-response style nonce and, when the module is served from another
origin, exactly that origin appended to `script-src`. `StudioContentSecurityPolicy::enhancement()`
is the published-page baseline. Neither admits a wildcard, a scheme-wide source or `unsafe-*`.
Before a same-origin authoring request is parsed, `SameOriginFetchMetadataPolicy` admits only the
browser's same-origin `fetch()` tuple; your session and CSRF verification still run after it, and
every operation is still authorized by your adapter.

### Previewing unsaved content

To render the current draft in the site's template, advertise `preview.render` and
`preview.cancel` on the preview port, enable `session.preview.enabled` and supply
`createPreviewBinding(element, port)` when mounting the hosted runtime. The binding
provides a preview client and a `stage` function for the complete unsaved draft.
Keep authorization, draft lifetime, template selection and rendering under host
control. Previewing a change must leave saved content and publication state intact.
Hosts without a preview binding can keep local rendering enabled by leaving the
preview session disabled.

## The pin

Alignment across the three parties is exact, never floating:

- **Studio → Producer:** Producer vendors the Studio contract corpus (schemas plus conformance
  vectors) at one exact release, recorded through the release, schema, and corpus manifests in
  [`resources/studio-contract/PIN.json`](../resources/studio-contract/PIN.json).
  `php tools/verify-contract.php` fails when a vendored byte disagrees with a recorded digest, so the
  contract your host runs against is provably the pinned one.
- **Producer → host:** pin the exact Producer version in your `composer.json` — an exact version
  string, never a range (`^`/`~`) — while Studio's contract is pre-release, and record the
  Producer and Studio pins you qualified in your own release evidence. Producer versions
  independently; Studio alignment travels only through `PIN.json`.
- **Re-pinning:** a contract change reaches you only as Studio release → Producer re-pin (one
  reviewed change) → Producer release → your pin bump. No stage is skipped and nothing floats;
  the protocol is recorded in the [host agreement](host-agreement.md). A wire-version mismatch at
  runtime surfaces as the `incompatible` refusal above — the remedy is always a pin correction.

Producer runs on PHP 8.1 or newer with `ext-json` and `ext-mbstring`, and adds no runtime Composer
dependencies to your tree.

## The runnable example

[`examples/minimal-host/`](../examples/minimal-host/README.md) is a complete, dependency-free
demonstration host: an in-memory implementation of the port interfaces, one wire operation served
end-to-end, and the demo composition rendered to a full HTML page under the CSP above — runnable
with `php -S localhost:8080 -t examples/minimal-host/public` on a clean clone. It is a
demonstration, never a production host; its README says what to try and what each part shows.
