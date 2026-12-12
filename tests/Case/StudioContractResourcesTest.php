<?php

/**
 * Prove typed release metadata and manifest-only testkit resource access.
 *
 * @since 0.2.0
 */

declare(strict_types=1);

namespace Kumwe\Producer\Tests\Case;

use Kumwe\Producer\Schema\StudioBrowserAsset;
use Kumwe\Producer\Schema\StudioContractResources;
use Kumwe\Producer\Schema\StudioDocumentSchemaRegistry;
use Kumwe\Producer\Tests\TestCase;

final class StudioContractResourcesTest extends TestCase
{
    public function testReleaseCoordinatesAreExactTypedAndImmutable(): void
    {
        $release = StudioContractResources::releaseRecord();
        $this->assertSame($release, StudioContractResources::releaseRecord(), 'Release parsing must be shared.');
        $this->assertSame('0.1-draft', $release->contractVersion(), 'The release-record version must match.');
        $this->assertSame('0.1.0-beta.14', $release->release(), 'The coordinated release must match.');
        $this->assertSame('0.1.0-draft.2', $release->protocolVersion(), 'The protocol version must match.');
        $this->assertSame(
            'sha256-tLxK0JVp+zVyvDeBhFeUp+yf8lEqBcPzZzA5d7Ibotc=',
            $release->corpusManifestDigest(),
            'The corpus-manifest SRI must match the coordinated release.'
        );
        $this->assertSame([], $release->claimedProfiles(), 'Beta must not invent conformance-profile claims.');
        $this->assertSame(8, count($release->packages()), 'Every coordinated package must remain pinned.');
        $this->assertSame(
            '83fac0b49c7cf91b8becbed507ded288c034b5b4',
            $release->sourceCommit(),
            'The npm-provenance-authenticated source commit must remain exact.'
        );
        $this->assertSame(8, count($release->packageIntegrities()), 'Every npm package must retain its integrity.');
        $this->assertSame(
            '636bf3ab8ebff37e2ad1bd75f2a818c06c39b314de251035851cb039ff727e04',
            $release->recordSha256(),
            'The exact release-record bytes must stay pinned.'
        );
        $this->assertSame(true, $release->releaseReady(), 'The published governed assets must make release ready.');
        $this->assertSame(
            [],
            $release->releaseBlockers(),
            'A ready release decision must carry no blockers.'
        );

        $profiles = $release->claimedProfiles();
        $profiles[] = 'attacker/profile';
        $this->assertSame([], $release->claimedProfiles(), 'Returned profile lists must not mutate authority.');
        $packages = $release->packages();
        $packages['@attacker/package'] = '9.9.9';
        $this->assertSame(8, count($release->packages()), 'Returned package maps must not mutate authority.');
    }

    public function testBrowserArtifactsAreManifestAndDigestBound(): void
    {
        $release = StudioContractResources::releaseRecord();
        $locators = $release->browserArtifacts();
        $this->assertSame('studio-assets.json', $locators->manifestName(), 'The manifest locator must be exact.');
        $this->assertSame(
            'studio-browser-0.1.0-beta.14',
            $locators->authoringArchiveStem(),
            'The published archive must retain its release-derived identity.'
        );
        $this->assertSame(
            '@kumwe/studio-renderer-web',
            $locators->enhancementPackage(),
            'The enhancement-runtime package must remain explicit.'
        );

        $manifest = StudioContractResources::browserManifestBytes();
        $this->assertSame(
            '74b7c70666e35ef3dc4e444a7c7ed5a99f126432f56a202557a5736a3236974d',
            hash('sha256', $manifest),
            'The public browser manifest bytes must match their package proof.'
        );
        $manifestDocument = json_decode($manifest, true, 512, JSON_THROW_ON_ERROR);
        if (!is_array($manifestDocument) || array_is_list($manifestDocument)) {
            throw new \RuntimeException('The browser manifest must decode to an object.');
        }
        $manifestAssets = is_array($manifestDocument['assets'] ?? null)
            ? $manifestDocument['assets']
            : [];
        $this->assertSame(73, count($manifestAssets), 'The exact outer-archive asset closure must remain fixed.');
        $roleCounts = [];
        foreach ($manifestAssets as $asset) {
            $role = is_array($asset) ? ($asset['role'] ?? null) : null;
            if (!is_string($role)) {
                throw new \RuntimeException('The browser manifest carries a malformed asset role.');
            }
            $roleCounts[$role] = ($roleCounts[$role] ?? 0) + 1;
        }
        ksort($roleCounts, SORT_STRING);
        $this->assertSame(
            [
                'browser-module' => 1,
                'documentation' => 32,
                'enhancement-runtime' => 1,
                'license' => 13,
                'notice' => 1,
                'release-record' => 1,
                'schema' => 24,
            ],
            $roleCounts,
            'The 74-member ustar proof must remain manifest plus the exact 73-role closure.'
        );
        $redistribution = array_values(array_filter(
            $manifestAssets,
            static fn (mixed $asset): bool => is_array($asset)
                && in_array($asset['role'] ?? null, ['license', 'notice'], true),
        ));
        $this->assertSame(
            [
                'LICENSE',
                'THIRD_PARTY_NOTICES.md',
                'third-party-licenses/codex-notifier-1.1.2.txt',
                'third-party-licenses/codex-tooltip-1.0.6.txt',
                'third-party-licenses/editorjs__caret-1.1.0.txt',
                'third-party-licenses/editorjs__dom-1.1.0.txt',
                'third-party-licenses/editorjs__editorjs-2.31.6.txt',
                'third-party-licenses/editorjs__helpers-1.2.2.txt',
                'third-party-licenses/lit__reactive-element-2.1.2.txt',
                'third-party-licenses/lit-3.3.3.txt',
                'third-party-licenses/lit-element-4.2.2.txt',
                'third-party-licenses/lit-html-3.3.3.txt',
                'third-party-licenses/lit-labs__ssr-dom-shim-1.6.0.txt',
                'third-party-licenses/types__trusted-types-2.0.7.txt',
            ],
            array_column($redistribution, 'path'),
            'Every Studio redistribution notice/license member must be preserved in manifest order.'
        );
        $this->assertSame(
            ['license' => 13, 'notice' => 1],
            array_count_values(array_column($redistribution, 'role')),
            'The complete Studio redistribution role closure must remain exact.'
        );
        $this->assertSame(
            29201,
            array_sum(array_column($redistribution, 'bytes')),
            'The redistributed notice/license byte envelope must remain exact.'
        );
        $browser = StudioContractResources::browserAsset('browser-module');
        $this->assertSame(1056579, $browser->bytes(), 'The Studio authoring module byte count must be exact.');
        $this->assertSame(
            $browser->contentHash(),
            hash('sha256', StudioContractResources::browserAssetBytes('browser-module')),
            'The authoring module bytes must match their manifest content hash.'
        );
        $enhancement = StudioContractResources::browserAsset('enhancement-runtime');
        $this->assertSame(
            '@kumwe/studio-renderer-web',
            $enhancement->package(),
            'The enhancement asset must retain its npm package authority.'
        );
        $this->assertSame(
            'sha256-F/WPXKLl5g4sK34u0GxcNX3GMpN/aOGaNa1JBQwv5XM=',
            $enhancement->integrity(),
            'The enhancement asset must retain its exact SRI.'
        );
        $this->assertThrows(
            static fn () => StudioContractResources::browserAsset('../unreleased'),
            \InvalidArgumentException::class,
            'The browser reader must expose only the closed role set.'
        );
        $this->assertThrows(
            static fn () => new StudioBrowserAsset(
                'browser-module',
                $browser->path(),
                '@kumwe/studio-renderer-web',
                $browser->bytes(),
                $browser->budgetBytes(),
                $browser->contentHash(),
                $browser->integrity(),
                true,
            ),
            \InvalidArgumentException::class,
            'A browser role cannot be relabelled as a different npm package.'
        );
    }

    public function testManifestBytesAndManifestedFixtureAreAvailableWithoutARoot(): void
    {
        $manifest = StudioContractResources::testkitManifestBytes();
        $digest = 'sha256-' . base64_encode(hash('sha256', $manifest, true));
        $this->assertSame(
            StudioContractResources::releaseRecord()->corpusManifestDigest(),
            $digest,
            'The byte reader must return the exact release-bound corpus manifest.'
        );

        $bytes = StudioContractResources::testkitBytes('fixtures/blueprint.product.example.json');
        $this->assertStringContains(
            '"kind": "blueprint"',
            $bytes,
            'The byte reader must select the exact Blueprint fixture.'
        );
    }

    public function testTraversalAndUnmanifestedResourceLookupsAreRefused(): void
    {
        $unsafe = [
            '',
            '/fixtures/blueprint.product.example.json',
            '../PIN.json',
            'fixtures/../PIN.json',
            'fixtures\\blueprint.product.example.json',
            "fixtures/blueprint\0.json",
            'fixtures//blueprint.product.example.json',
            'corpus-manifest.json',
            'fixtures/not-released.json',
        ];
        foreach ($unsafe as $relative) {
            $this->assertThrows(
                static fn () => StudioContractResources::testkitBytes($relative),
                \InvalidArgumentException::class,
                'The resource lookup must refuse ' . var_export($relative, true) . '.'
            );
        }
    }

    public function testPackageReadersRefuseLinksAndOversizedFilesBeforeUse(): void
    {
        $directory = sys_get_temp_dir() . '/producer-resource-reader-' . bin2hex(random_bytes(8));
        if (!mkdir($directory, 0700)) {
            throw new \RuntimeException('Could not create the isolated resource-reader test directory.');
        }
        $ordinary = $directory . '/ordinary.json';
        $oversized = $directory . '/oversized.json';
        $linked = $directory . '/linked.json';
        $assets = $directory . '/browser/assets';
        if (!mkdir($assets, 0700, true)) {
            throw new \RuntimeException('Could not create the isolated browser asset directory.');
        }
        $module = $assets . '/studio-browser-0123456789abcdef.min.js';
        file_put_contents($ordinary, '{}');
        file_put_contents($oversized, str_repeat('x', 1048577));
        if (!symlink($ordinary, $linked)) {
            throw new \RuntimeException('Could not create the isolated resource-reader symlink.');
        }

        try {
            $resourceReader = new \ReflectionMethod(StudioContractResources::class, 'fileBytes');
            $bytes = str_repeat('x', StudioContractResources::browserAsset('browser-module')->budgetBytes());
            file_put_contents($module, $bytes);
            $this->assertSame(
                $bytes,
                $resourceReader->invoke(null, $module),
                'The authoring module must be readable up to its exact published budget.'
            );
            file_put_contents($module, 'x', FILE_APPEND);
            $this->assertThrows(
                static fn () => $resourceReader->invoke(null, $module),
                \RuntimeException::class,
                'The authoring module must not exceed its published budget.'
            );
            foreach ([StudioContractResources::class, StudioDocumentSchemaRegistry::class] as $class) {
                $reader = new \ReflectionMethod($class, 'fileBytes');
                $this->assertSame('{}', $reader->invoke(null, $ordinary), $class . ' must read a bounded file.');
                $this->assertThrows(
                    static fn () => $reader->invoke(null, $oversized),
                    \RuntimeException::class,
                    $class . ' must refuse a file beyond its fixed read cap.'
                );
                $this->assertThrows(
                    static fn () => $reader->invoke(null, $linked),
                    \RuntimeException::class,
                    $class . ' must refuse a symbolic-link resource.'
                );
            }
        } finally {
            @unlink($module);
            @rmdir($assets);
            @rmdir(dirname($assets));
            @unlink($linked);
            @unlink($oversized);
            @unlink($ordinary);
            @rmdir($directory);
        }
    }
}
