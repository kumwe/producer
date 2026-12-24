// Prepare one coordinated Studio beta PR. Only the existing bounded PHP importer writes the contract.
import assert from 'node:assert/strict';
import { execFile, execFileSync } from 'node:child_process';
import { createHash } from 'node:crypto';
import { appendFileSync, mkdtempSync, readFileSync, rmSync, writeFileSync } from 'node:fs';
import { tmpdir } from 'node:os';
import { join } from 'node:path';
import { promisify } from 'node:util';

const repository = 'https://github.com/kumwe/studio';
const registry = 'https://registry.npmjs.org';
const root = 'resources/studio-contract';
const read = path => readFileSync(path, 'utf8');
const json = path => JSON.parse(read(path));
const digest = (bytes, algorithm = 'sha256', encoding = 'hex') => createHash(algorithm).update(bytes).digest(encoding);
const sri = bytes => 'sha512-' + digest(bytes, 'sha512', 'base64');

async function download(url) {
    const { stdout } = await promisify(execFile)('curl', [
        '--fail', '--silent', '--show-error', '--location', '--proto', '=https',
        '--retry', '3', '--max-time', '120', '--max-filesize', '16777216', url,
    ], { encoding: 'buffer', maxBuffer: 16777216 });
    return stdout;
}
const remote = async url => JSON.parse(await download(url));

export function beta(version) {
    const match = /^0\.1\.0-beta\.(0|[1-9]\d{0,8})$/.exec(version);
    assert(match, 'Only the current Studio beta train can advance automatically');
    return Number(match[1]);
}

export function verifyProvenance(proof, subject, hash, commit) {
    const { subject: subjects, predicate, predicateType } = proof;
    assert.equal(predicateType, 'https://slsa.dev/provenance/v1');
    assert.deepEqual(subjects, [{ name: subject, digest: { sha512: hash } }]);
    const build = predicate.buildDefinition;
    assert.deepEqual(build.externalParameters.workflow, {
        ref: 'refs/heads/main', repository, path: '.github/workflows/version-packages.yml',
    });
    assert(build.resolvedDependencies.some(entry =>
        entry.uri === 'git+' + repository + '@refs/heads/main' && entry.digest.gitCommit === commit));
    const invocation = predicate.runDetails.metadata.invocationId;
    assert.match(invocation, /^https:\/\/github\.com\/kumwe\/studio\/actions\/runs\/\d+\/attempts\/\d+$/);
    return invocation.split('/attempts/')[0];
}

function verifiedBundles(directory, names, version) {
    const dependencies = Object.fromEntries(names.map(name => [name, version]));
    writeFileSync(join(directory, 'package.json'), JSON.stringify({ private: true, dependencies }));
    const registryFlag = '--registry=' + registry;
    execFileSync('npm', ['install', '--ignore-scripts', '--no-audit', '--no-fund', registryFlag], { cwd: directory });
    const audit = JSON.parse(execFileSync('npm', ['audit', 'signatures', '--json', '--include-attestations', registryFlag],
        { cwd: directory, maxBuffer: 16777216 }));
    assert.deepEqual(audit.invalid, []);
    assert.deepEqual(audit.missing, []);
    return audit.verified;
}

async function npmPackage(directory, name, version, commit, verified) {
    const short = name.split('/')[1];
    const metadata = await remote(registry + '/@kumwe%2f' + short + '/' + version);
    assert.equal(metadata.name, name);
    assert.equal(metadata.version, version);
    const { tarball, shasum, integrity, attestations } = metadata.dist;
    const attestation = registry + '/-/npm/v1/attestations/@kumwe%2f' + short + '@' + version;
    assert.equal(attestations.url, attestation);
    assert.equal(tarball, registry + '/' + name + '/-/' + short + '-' + version + '.tgz');
    const bytes = await download(tarball);
    assert.equal(sri(bytes), integrity);
    assert.equal(digest(bytes, 'sha1'), shasum);
    const evidence = verified.find(item => item.name === name && item.version === version);
    assert(evidence && evidence.attestations.url === attestation, 'No verified npm provenance for ' + name);
    const bundle = evidence.attestationBundles.find(a => a.predicateType === 'https://slsa.dev/provenance/v1').bundle;
    const statement = JSON.parse(Buffer.from(bundle.dsseEnvelope.payload, 'base64'));
    const workflow = verifyProvenance(statement, 'pkg:npm/%40kumwe/' + short + '@' + version, digest(bytes, 'sha512'), commit);
    writeFileSync(join(directory, short + '.tgz'), bytes);
    return { workflow, record: { name, version, tarball, sha256: digest(bytes), shasum, integrity, bytes: bytes.length, attestation } };
}

async function browserArchive(directory, release, previous) {
    const tag = release.tag_name;
    const archiveStem = tag.replace('studio-v', 'studio-browser-');
    const asset = release.assets.find(entry => entry.name.endsWith('.tar'));
    assert.match(asset.digest, /^sha256:[a-f0-9]{64}$/);
    const file = archiveStem + '-' + asset.digest.slice(7, 23) + '.tar';
    const base = repository + '/releases/download/' + tag + '/';
    async function get(name) {
        const metadata = release.assets.find(entry => entry.name === name);
        assert.equal(metadata.browser_download_url, base + name);
        const bytes = await download(base + name);
        assert.equal(metadata.digest, 'sha256:' + digest(bytes));
        assert.equal(metadata.size, bytes.length);
        writeFileSync(join(directory, name), bytes);
        return bytes;
    }
    const [bytes, checksum] = await Promise.all([get(file), get(file + '.sha256')]);
    assert.equal(checksum.toString(), digest(bytes) + '  ' + file + '\n');
    assert(bytes.length <= previous.budgetBytes);
    const manifest = execFileSync('tar', ['-xOf', join(directory, file), archiveStem + '/studio-assets.json']);
    const archive = { file, bytes: bytes.length, budgetBytes: previous.budgetBytes, sha256: digest(bytes),
        sha512: digest(bytes, 'sha512'), integrity: sri(bytes), manifestSha256: digest(manifest), members: previous.members };
    return {
        archiveStem, status: 'verified-publication',
        candidate: { archive, checksum: { file: file + '.sha256', bytes: checksum.length, sha256: digest(checksum) } },
        publication: { status: 'available', tag, releaseUrl: repository + '/releases/tag/' + tag,
            archiveUrl: base + file, checksumUrl: base + file + '.sha256' },
    };
}

async function collect(directory, version, previous) {
    const tag = 'studio-v' + version;
    const release = await remote('https://api.github.com/repos/kumwe/studio/releases/tags/' + tag);
    assert.equal(release.tag_name, tag);
    assert(release.prerelease && !release.draft);
    const checkout = join(directory, 'studio');
    execFileSync('git', ['clone', '-q', '--depth=1', '--branch', tag, repository + '.git', checkout]);
    const commit = execFileSync('git', ['-C', checkout, 'rev-parse', 'HEAD'], {encoding: 'utf8'}).trim();
    assert.match(commit, /^[a-f0-9]{40}$/);
    assert(release.body.includes('Publication source: `' + commit + '`'));
    const contract = json(join(checkout, 'studio-release.json'));
    assert.equal(contract.release, version);
    const names = Object.keys(json(root + '/studio-release.json').packages);
    assert.deepEqual(Object.keys(contract.packages).sort(), [...names].sort());
    const verified = verifiedBundles(directory, names, version);
    const [browser, ...artifacts] = await Promise.all([
        browserArchive(directory, release, previous.browserArchive.candidate.archive),
        ...names.map(name => npmPackage(directory, name, version, commit, verified)),
    ]);
    const workflow = artifacts[0].workflow;
    assert(artifacts.every(entry => entry.workflow === workflow));
    return { kind: previous.kind, release: version, source: { commit, repository, workflow },
        packages: artifacts.map(entry => entry.record), browserArchive: browser };
}

export function countCorpus(manifest) {
    return manifest.groups.reduce((total, group) => total + group.files.length, 0);
}

function coordinates() {
    const record = json(root + '/studio-release.json');
    const assets = json(root + '/browser/studio-assets.json').assets;
    return {
        release: record.release,
        releaseHash: digest(read(root + '/studio-release.json')),
        corpusDigest: record.corpusManifestDigest,
        corpusCount: countCorpus(json(root + '/testkit/corpus-manifest.json')),
        moduleBytes: assets.find(asset => asset.role === 'browser-module').bytes,
        enhancement: assets.find(asset => asset.role === 'enhancement-runtime').integrity,
    };
}

// Keep independent exact pins in the importer, runtime, smoke tests and archive verification.
export function rotateArchivePins(source, old, next) {
    for (const key of ['sha512', 'integrity']) {
        for (const offset of [0, 64]) {
            source = source.replaceAll(old.archive[key].slice(offset, offset + 64), next.archive[key].slice(offset, offset + 64));
        }
    }
    for (const key of ['bytes', 'sha256', 'manifestSha256']) {
        source = source.replaceAll(String(old.archive[key]), String(next.archive[key]));
    }
    source = source.replaceAll(old.checksum.sha256, next.checksum.sha256);
    return source.replace(/(CHECKSUM_BYTES = |'checksum_bytes' => )\d+/g, (_, prefix) => prefix + next.checksum.bytes);
}

function update(directory, previous, evidence) {
    const before = coordinates();
    const version = evidence.release;
    const path = 'tools/studio-' + version + '-evidence.json';
    const edit = (file, transform) => writeFileSync(file, transform(read(file)));
    writeFileSync(path, JSON.stringify(evidence, null, 2) + '\n');
    const candidate = evidence.browserArchive.candidate;
    for (const file of ['tools/import-studio-contract.php', 'src/Schema/StudioContractResources.php',
        'tools/verify-archive.php', 'tools/verify-contract.php', 'tests/Case/StudioContractResourcesTest.php']) {
        edit(file, source => rotateArchivePins(source, previous.browserArchive.candidate, candidate));
    }
    execFileSync('php', ['tools/import-studio-contract.php', join(directory, 'studio'), path,
        ...['studio.tgz', 'studio-renderer-web.tgz', candidate.archive.file, candidate.checksum.file]
            .map(file => join(directory, file))], { stdio: 'inherit' });

    const after = coordinates();
    const current = json('resources/capabilities/v1.json').release;
    assert.match(current, /^0\.\d+\.\d+$/);
    const next = '0.' + (Number(current.split('.')[1]) + 1) + '.0';
    for (const file of ['capabilities', 'public-api', 'service-map']) {
        edit('resources/' + file + '/v1.json', text => text.replace('"release": "' + current + '"', '"release": "' + next + '"'));
    }
    for (const file of ['README.md', 'docs/host-agreement.md', 'docs/host-guide.md', 'docs/release-record.md',
        'docs/releasing.md', 'smoke.php', 'tools/verify-archive.php', 'tools/verify-contract.php',
        'tests/Case/StudioContractResourcesTest.php']) {
        edit(file, text => text
            .replace(/\bbeta\.\d+\b/g, label => label === before.release.split('-')[1] ? version.split('-')[1] : label)
            .replaceAll(previous.source.commit, evidence.source.commit)
            .replaceAll(previous.source.workflow, evidence.source.workflow)
            .replaceAll(before.releaseHash, after.releaseHash)
            .replaceAll(before.corpusDigest, after.corpusDigest)
            .replace(new RegExp('\\b' + before.corpusCount + '\\b', 'g'), String(after.corpusCount))
            .replaceAll(String(before.moduleBytes), String(after.moduleBytes))
            .replaceAll(before.enhancement, after.enhancement)
            .replace('kumwe/producer:' + current, 'kumwe/producer:' + next)
            .replace('CHANGELOG.md / ' + current, 'CHANGELOG.md / ' + next));
    }
    edit('docs/release-record.md', text => text.replace(/(path: (resources\/[\w/.-]+)\n +sha256: )[a-f0-9]{64}/g,
        (_, prefix, file) => prefix + digest(readFileSync(file))));
    const date = new Date().toISOString().slice(0, 10);
    edit('CHANGELOG.md', text => text.replace('## ' + current + ' —', '## ' + next + ' — ' + date +
        '\n\n- Adopt Studio `' + version + '` from `' + evidence.source.commit +
        '`.\n  Refresh the eight npm records, browser assets, contract and detached checksum.\n\n## ' + current + ' —'));
    for (const check of ['verify-contract', 'verify-release-ready']) {
        execFileSync('php', ['tools/' + check + '.php'], { stdio: 'inherit' });
    }
    if (process.env.GITHUB_OUTPUT) appendFileSync(process.env.GITHUB_OUTPUT, 'version=' + version + '\n');
}

if (import.meta.main) {
    const current = coordinates().release;
    const version = (await remote(registry + '/@kumwe%2fstudio/beta')).version;
    if (beta(version) > beta(current)) {
        const directory = mkdtempSync(join(tmpdir(), 'producer-update-'));
        try {
            const previous = json('tools/studio-' + current + '-evidence.json');
            update(directory, previous, await collect(directory, version, previous));
        } finally {
            rmSync(directory, { recursive: true, force: true });
        }
    } else {
        console.log('No newer Studio beta.');
    }
}
