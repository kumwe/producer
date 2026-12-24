# Changelog

Delivered, repository-verified behaviour. Current development priorities are in
[docs/roadmap.md](docs/roadmap.md).

## 0.13.0 — 2026-12-24

- Adopt Studio `0.1.0-beta.27` from `bf5be4743bd05c705eb3a7b9deade7f15b63f682`.
  Refresh the eight npm records, browser assets, contract and detached checksum.
- Render nested rows with responsive, proportional and fixed widths. Preserve visual order per
  device, section alignment, spacing, and line numbering for code blocks.
- Emit validated scroll effects for the pinned parallax runtime. Hosts can preview the same
  effects in a script-free frame through the web renderer.
- Check for newer Studio betas daily and prepare a reviewable release proposal.

## 0.12.0 — 2026-12-23

- Adopt Studio `0.1.0-beta.26` from `8e026d409a26729f68bea6069a26048c4f374818`.
  Refresh all eight npm records, browser assets, archive and detached checksum.
- Hosts can bind a draft preview to their own page renderer through the Studio browser
  runtime. Deploy the updated browser module and its integrity value together.
  See the [host guide](docs/host-guide.md#previewing-unsaved-content).

## 0.11.0 — 2026-12-21

- Adopt Studio `0.1.0-beta.25` from `58b11870ed5ba4964efd5684d1475af150cede29`.
  Verify the eight published npm packages, browser archive, detached checksum, 55 schemas
  and 320 testkit files. Deploy the new browser assets and integrity values together.
- Support mixed Studio and host blocks through `includeProductionContent`. Enable Studio
  design controls and animation independently through `includeProductionPresentation`.
  Regenerate the layout definitions and migrate existing revision locks before opting in.
- Validate Studio themes and standalone website settings. Pass `siteStyle` to `RenderContext`
  for per-level typography roles, local fonts, line and bullet decorations, layout spacing,
  card and button styles and motion defaults. See the [host guide](docs/host-guide.md#using-studio-visual-styles).

## 0.10.0 — 2026-12-21

- Adopt Studio `0.1.0-beta.22` from `4b5ccbf77c1a7f959f23fb9c08d36ece5a61b5aa`.
  Verify all eight npm package digests, browser assets, archive and checksum. The updated
  Blueprint, command and theme schemas ship with 320 testkit files.
- Enable Studio visual styles by default for responsive layouts, image framing, card icons
  and surfaces, page typography, local text overrides, badge colours and motion. Refresh
  cached CSS and use the new asset URLs and integrity hashes together. See the
  [host rollout steps](docs/host-guide.md#using-studio-visual-styles).
- Document current package installation, live version/build badges and the Core host contract.
- Replace completed handoff instructions with a durable release record; preserve all API, Studio
  pin, corpus and archive checks and the ongoing Twig integration objective.

## 0.9.0 — 2026-12-12

- Adopt Studio `0.1.0-beta.14` from `83fac0b49c7cf91b8becbed507ded288c034b5b4`.
  Vite 8.4.2 changes the browser and rich-text output. Update host asset URLs and integrity
  hashes together. The PHP API, wire protocol, schemas and conformance corpus are unchanged.
- Verify the eight published npm tarballs and their provenance, plus the released browser archive
  and detached checksum.

## 0.8.0 — 2026-12-12

- Adopt Studio `0.1.0-beta.13` from `3cdcce41a30c607d91615054c4a1f385a411699c`.
  The hosted editor displays bound values on the canvas, respects field adapter permissions,
  and keeps authoring controls accessible on narrow screens.
- Verify the eight npm packages, browser archive and detached checksum against the published release.
  The 76 public PHP types, 55 schemas, 307 corpus files and wire protocol are unchanged.

## 0.7.0 — 2026-12-12

- Re-pin to Studio `0.1.0-beta.11` at source commit
  `6b1068000ee21044db2136c51a24aec2f8506506`. Hosted authoring targets can now specify
  `coreLayout` so the editor and host can agree on child types, renderers and layout locks.
- Import the verified npm browser assets, GitHub archive and detached checksum. Replay the
  expanded 307-member corpus against 55 schemas. The PHP API and wire version are unchanged.
- Read the authoring module up to its published 1,114,112-byte limit. Other individual
  package resources retain the existing 1 MiB limit.

## 0.6.0 — 2026-09-30

- Re-pin to Studio `0.1.0-beta.9` at source commit
  `883f00ce1dd797e0d4b772660fe0d61e25a71d33`. The canvas keyboard controls expose their
  translated accessible name and role while Enter and F2 open the selected block’s controls.
- Import the published npm browser assets and governed GitHub archive/checksum with their exact
  digests. The PHP API, wire version, 55 schemas and 301-member corpus remain compatible.

## 0.5.0 — 2026-09-29

- Re-pin to Studio `0.1.0-beta.8` at source commit
  `9b9c292781cc611396d22207aefd68d106459878`. The scrolling Outline remains keyboard-accessible
  even when empty.
- Import the published npm browser assets and governed GitHub archive/checksum with their exact
  digests. The PHP API, wire version, 55 schemas and 301-member corpus remain compatible.

## 0.4.0 — 2026-09-29

- Re-pin to the coordinated Studio `0.1.0-beta.7` release at source commit
  `616afb76684fbfa2b68f9be3aace9ca19bd6ad2e`. The browser runtime preserves unsaved entry values
  and presentation across consecutive saves, and applies per-mount message overrides to the
  hosted chooser, editor and save confirmation.
- Import the published npm browser assets and governed GitHub archive/checksum with their exact
  digests. The PHP API, wire version, 55 schemas and 301-member corpus remain compatible.

## 0.3.0 — 2026-09-09

- Added the `Kumwe\Producer\Deployment` layer, adopting the Studio reference host's deployment
  emitter and transport verifiers at the pinned `0.1.0-beta.3` release. `StudioBrowserAssetLocator`
  resolves the pinned browser module and enhancement runtime to integrity-bound URLs in the npm
  package layout (a public registry CDN such as `https://cdn.jsdelivr.net/npm`, or a mirror) or the
  extracted release-directory layout, and renders the exact integrity-checked script elements.
  `StudioDeploymentEmitter` proves a `studio-deployment` document against the pinned schema, binds
  it to the exact release, bounds it to the browser bootstrap's 2 MiB / depth-16 allocation, checks
  that it selects its own target and that a hosted launch, session, protocol and operation map
  agree, then emits the inert `data-kumwe-studio` target and `application/json` block with
  markup-safe escaping. `StudioContentSecurityPolicy` publishes the manifest's authoring and
  enhancement policies with a fresh style nonce and only exact extra script origins.
  `SameOriginFetchMetadataPolicy` admits the same-origin `fetch()` tuple before any body is read.
- `StudioDocumentSchemaRegistry` now compiles and validates the contextual authoring documents:
  `reusable-content-type`, `studio-config`, `studio-deployment` and `host-capabilities` as whole
  documents, and every named definition of `authoring-target`, `authoring-session` and
  `authoring-save` (and of any other pinned schema) through `validateDefinition()`, so a host proves
  each authoring-port argument and result against exactly the definition the wire names.
- `StudioBrowserAsset::packagePath()` exposes the pin-bound `dist/browser/…` path inside the owning
  npm package.

## 0.2.2 — 2026-09-08

- Ship canonical version 2 API, capability and construction manifests, complete public API documentation,
  and the migration handoff in source and Composer archives. Preserve the existing 70-type API pin,
  exact Studio contract and host-owned authority boundary.
- Verify generated governance metadata against the reflected public API and declared archive boundary.

- Remove delivered runtime, browser-artifact and publication work from the forward roadmap;
  retain the separate deployment-emitter and Twig-bridge objectives and published release evidence.

## 0.2.1 — 2026-09-07

- Unify PR and post-rebase release gates, dynamic release identity, tested publication retries,
  and administrator setup across the package family. Preserve immutable release and dependency evidence requirements.

- Refuse terminal line feeds in typed money and drawing color values; own direct rendering-value boundary tests and enforce package test ownership.
- Require protected main and immutable stable publication, with tested release-heading and integrity refusals.
- App composition, authorization, persistence, lifecycle and delivery tests remain host-owned.

## 0.2.0 - 2026-09-01

- Re-pinned Producer to the provenance-backed Studio `0.1.0-beta.3` publication at exact source
  commit `42b149251a9f17a2ef8f32db0d9dd1ac2fcfec8a`: byte-identical release records, all 55 protocol
  schemas, all 301 testkit corpus members, manifest digests, package coordinates, protocol version,
  and the deliberately empty conformance-profile claim are now one fail-closed contract proof.
- Bound all eight coordinated Studio npm packages to their exact tarball sizes, SHA-1 shasums,
  SHA-256 hashes, SHA-512 integrity values, and npm provenance attestations. Added typed access to
  the Studio asset manifest and its exact browser-module and enhancement-runtime bytes, with
  package paths, byte budgets, content hashes, and SRI values verified end to end. The package now
  also preserves and independently verifies all fourteen manifest-declared Studio and third-party
  redistribution notice/license files.
- Verified the exact non-vendored Studio browser archive and detached checksum against the
  governed GitHub prerelease downloads: deterministic regular-file ustar, 74 members, fixed byte
  budget, SHA-256, SHA-512/SRI, inner-manifest digest, and byte equality with every
  manifest-declared npm member. The PIN binds the published envelope and its live governed URLs
  without shipping the 1.4 MB release assets in Producer's Composer archive.
- Hardened the deterministic importer so Studio release, schema, corpus-manifest, and member bytes
  come only from bounded ordinary blobs in the exact evidence commit, never a dirty checkout. Git
  plumbing uses a canonical executable, sanitized configuration environment, and disabled replace
  objects so `refs/replace` cannot substitute the evidence tree.
  Canonical inputs reject final and ancestor links; regular-file reads preflight identity and size;
  npm packages use a bounded streaming gzip/type-0-ustar reader that rejects links, special members,
  oversized inflation, and compressed bombs before retaining member bytes. Contract replacement
  now has checked rollback, explicit recovery state when rollback itself fails, and post-commit
  backup cleanup that cannot misreport a successfully installed generation as failed.
- Restored the seven released authoring operations, their schemas and fixtures, and the optional
  authoring port interface. The wire now reproduces the pinned Studio release's
  thirty-one-operation, ten-port registry exactly, with no alternate host-specific paths.
- Cleared the recorded release blocker: the governed Studio GitHub prerelease
  `studio-v0.1.0-beta.3` publishes both exact outer-archive assets, the deterministic importer
  re-ran against those public downloads, and the pin's release-readiness state is `ready` with no
  blockers. The importer and installed-runtime verification now require the published envelope —
  live governed tag, release, archive, and checksum URLs — instead of a blocked local candidate.
- Replaced the split idempotency lookup/write seam with one host-atomic mutation boundary for
  keyed and unkeyed mutations. Hosts can commit trusted scope, mutation, audit, and an optional
  protected replay representation together; replay may deterministically rehydrate secrets, and
  an explicitly safe failed lifecycle can commit and replay its typed refusal without repeating
  the mutation.
- Added typed refusal categories on responses, canonical HostError replay decoding, optional
  revisions on non-artifact conflicts, and the public UTF-16 member comparator needed by hosts.
- Made published rendering fail closed on exact host-bound type/version/revision coordinates;
  the core draft catalog no longer invents block revisions. Added closed preview-marker
  injection and exact inventory reconciliation plus available/hidden/unavailable binding results.
- Added clean Composer install and strict PSR-4 smoke proof, a reviewed public-API snapshot, a
  package/layer architecture gate, and PHP 8.5 to both pull-request and release matrices.
- Restricted Composer archives to the runtime library, public API manifest, exact Studio contract,
  license, readme, and a shipped no-dev smoke; development and generated state never crosses the
  distribution boundary.
- Added a sealed, exact-corpus-backed document-schema registry for all thirteen published runtime
  document kinds, with closed local and cross-document references, bounded reviewed patterns,
  deterministic diagnostics, and hostile corpus proof. Added immutable typed release coordinates
  plus manifest-bound testkit resource access so consumers can delete schema/corpus mirrors.
- Hardened canonical admission to reject invalid UTF-8, non-JSON PHP shapes, excessive nesting,
  non-finite numbers, and values outside the interoperable ECMAScript safe-integer range; schema
  equality now keeps adjacent large integers exact, and package-resource reads are bounded,
  regular-file-only, identity-checked operations.

## 0.1.0 - 2026-08-28

- The wire layer: request envelopes against the contract grammars with real duplicate-member
  detection, the closed operation registry of thirty-one operations across ten ports proven
  byte-identical to the pinned registry document, the error taxonomy with non-echoing messages
  and category-bounded retry hints, and a dispatcher that hands authorization to the host first,
  replays idempotent outcomes without re-applying, and never discloses an internal.
- The renderer engine: all forty-five catalog block types with semantic no-JavaScript fallbacks,
  one escaping path, security fallbacks, a bounded unknown-type fallback, document-order
  enhancement requests, and deterministic bytes — proven by the eight renderer conformance
  vectors and the eight rich-text projection fixtures.
- Static deterministic stylesheets: the base vocabulary with reduced motion, scoped styles
  through a closed grammar with hard bounds, and theme tokens as sorted custom properties.
- The schema-property profile: eval-free admission and instance validation proven by all
  sixty-two conformance vectors, with adversarial reference fan-out defused by memoization.
- The canonical serializer: byte-identical cross-language JSON proven by the canonical corpus,
  including UTF-16 surrogate member ordering and both rejection vectors.
- Founding: charter, host agreement, engineering standard, porting guide, releasing policy,
  package skeleton, the digest-pinned Studio contract, and the check lane.
