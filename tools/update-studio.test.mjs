import assert from 'node:assert/strict';
import test from 'node:test';
import { readFileSync } from 'node:fs';
import { beta, countCorpus, rotateArchivePins, verifyProvenance } from './update-studio.mjs';

test('new command and negative vectors advance the full corpus count', () => {
    const manifest = JSON.parse(readFileSync('resources/studio-contract/testkit/corpus-manifest.json'));
    const count = countCorpus(manifest);
    manifest.groups.find(entry => entry.path === 'invalid').files.push({}, {});
    manifest.groups.find(entry => entry.path === 'vectors/command').files.push({});
    assert.equal(countCorpus(manifest), count + 3);
});

test('beta discovery excludes floating versions, other release lines and RCs', () => {
    assert(beta('0.1.0-beta.11') > beta('0.1.0-beta.9'));
    for (const value of ['latest', '0.1.0-rc.1', '0.1.0', '0.1.0-beta.04', '0.2.0-beta.1']) {
        assert.throws(() => beta(value));
    }
});

test('attested package, source, release workflow and archive digest must agree', () => {
    const repository = 'https://github.com/kumwe/studio';
    const commit = '6'.repeat(40);
    const hash = 'c'.repeat(128);
    const name = 'pkg:npm/%40kumwe/studio@0.1.0-beta.26';
    const proof = {
        subject: [{ name, digest: { sha512: hash } }],
        predicateType: 'https://slsa.dev/provenance/v1',
        predicate: {
            buildDefinition: {
                externalParameters: { workflow: { path: '.github/workflows/version-packages.yml', repository, ref: 'refs/heads/main' } },
                resolvedDependencies: [{ uri: 'git+' + repository + '@refs/heads/main', digest: { gitCommit: commit } }],
            },
            runDetails: { metadata: { invocationId: repository + '/actions/runs/123/attempts/1' } },
        },
    };
    assert.equal(verifyProvenance(proof, name, hash, commit), repository + '/actions/runs/123');
    assert.throws(() => verifyProvenance(proof, name, hash, 'd'.repeat(40)));
    assert.throws(() => verifyProvenance(proof, name, 'a'.repeat(128), commit));
    assert.throws(() => verifyProvenance(proof, name + '0', hash, commit));
    proof.predicate.buildDefinition.externalParameters.workflow.ref = 'refs/heads/topic';
    assert.throws(() => verifyProvenance(proof, name, hash, commit));
});

test('rotate exact SHA-512 pins with both PHP indentation styles and preserve the budget', () => {
    const evidence = beta => JSON.parse(readFileSync('tools/studio-0.1.0-beta.' + beta + '-evidence.json')).browserArchive.candidate;
    const old = evidence(25);
    const next = evidence(26);
    for (const indent of ['    ', '        ']) {
        const split = value => value.slice(0, 64) + "'\n" + indent + ". '" + value.slice(64);
        const pins = data => [split(data.archive.sha512), split(data.archive.integrity),
            data.archive.budgetBytes, data.archive.bytes, data.archive.manifestSha256, data.checksum.sha256].join('\n');
        assert.equal(rotateArchivePins(pins(old), old, next), pins(next));
    }
});
