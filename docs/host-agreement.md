# The host agreement

This document records the contract between Producer and any host application, and between Producer
and Studio. Every clause is host-neutral; adopting another host needs no new agreement.

## What the host implements

Producer defines small PHP interfaces for the authoritative concerns. The host implements them
with its own services and hands them to Producer at the boundary:

| Interface concern | Host supplies | Producer guarantees |
| --- | --- | --- |
| Authorization | The decision for every operation, re-checked per request, item-scoped | Fails closed on refusal; never caches an allow |
| Artifact storage | Versioned persistence with expected-revision writes | Hands over only canonical, schema-valid bytes |
| Authoring | Target resolution, reusable-type discovery, save planning, sessions, and the four save/start mutations | Routes only the seven operations in the pinned authoring contract; the port remains optional |
| Mutation boundary | One transaction spanning mutation, audit, and optional trusted replay scope; protected outcome storage and rehydration | Deterministic replay identity, changed-intent refusal, and no prescribed plaintext storage shape |
| Media | Upload sessions and asset resolution through the host's media service | Policy-vector-conformant refusals |
| Localization | Message catalogues through the host's translation chain | Falls back rather than throwing on a missing key |

The closed wire has thirty-one operations across exactly ten operational ports: artifact,
authoring, localization, media, model, permission, preview, recovery, resource, and telemetry.
Authorization and the atomic mutation boundary are mandatory cross-cutting host services, not
additional wire ports.

## What the host embeds

- Producer's render result — an HTML fragment, its generated stylesheet, and the enhancement
  need signal — inside the host's own templates. Producer never owns a
  page; the host's layout, navigation, language, and direction wrap the fragment.
- Studio's approved prebuilt browser artifacts, served as immutable static files under the host's
  cache and Content-Security-Policy discipline. Producer's current pin verifies the browser module
  and public enhancement runtime from their published npm package paths, and binds Studio
  `0.1.0-beta.13`'s deterministic 74-member outer archive and detached checksum to the exact assets
  the governed GitHub prerelease publishes at the recorded URLs. A host downloads that governed
  archive; it must not relabel an npm tarball or reconstruct its own archive as that governed
  release artifact. A host may instead let pages load the same bytes from a public npm registry
  CDN or a mirror that preserves the package layout: `Kumwe\Producer\Deployment` resolves the
  exact package, version, path and SRI value for either layout, so the browser refuses any bytes
  that differ from the pin, and the host admits only that exact origin in its `script-src`.

## What Producer promises the host

- Every response and every rendered artifact validates against the pinned Studio schemas.
- Rendering is deterministic: same composition, same theme, same Producer release — identical
  output bytes.
- Published HTML works without JavaScript; enhancements are additive and come only from Studio's
  versioned runtime, requested through data attributes, never generated.
- Draft and preview rendering use bounded semantic fallback for unresolved blocks. Published
  rendering requires every node's exact type/version/revision lock to be bound by the trusted host
  and fails closed before returning markup when one is unavailable or ambiguous.
- No hidden I/O: Producer performs no network, filesystem, or database access of its own at
  runtime. Every effect flows through a host-implemented interface.
- Every mutation is released only after the host's atomic execution boundary commits its effect
  and audit. A keyed mutation also commits a protected replay representation; explicitly safe
  failed state may commit with its typed refusal, while every ordinary failure rolls back.

## The pin protocol

1. Studio publishes a coordinated release: one record naming every package version, the wire
   version, and the corpus digest; provenance for every package; a manifest for the exact browser
   assets; and the approved outer browser archive with its detached checksum.
2. Producer vendors that corpus under [`resources/studio-contract/`](../resources/studio-contract/)
   with [`PIN.json`](../resources/studio-contract/PIN.json) recording the exact source, and
   `php tools/verify-contract.php` fails when a vendored byte disagrees with the recorded digests.
3. The host pins Producer exactly (no version ranges while Studio's contract is pre-release), and
   records the Producer and Studio pins it qualified in its own release evidence.
4. A Studio contract change reaches a host only as: Studio release → Producer re-pin (one change,
   its own review) → Producer release → host pin bump. No stage may be skipped; nothing floats.

The current Studio `0.1.0-beta.13` pin proves its source commit, eight npm packages, 55 schemas, 307
corpus members, browser module, and enhancement runtime, and claims zero conformance profiles. Its
outer archive is byte- and manifest-verified against the governed GitHub prerelease downloads and
deliberately not vendored. Its release-readiness state is ready: Studio publishes the exact archive
and detached checksum at the recorded governed URLs, and the pin binds them.

## Raising a mismatch

A need the pinned contract cannot express is raised as an issue in the Studio repository and
recorded in Producer's roadmap; Producer never adds a proprietary extension to the wire, and a
host never paraphrases a canonical document to avoid a re-pin.
