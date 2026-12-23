// Publish only verified artifacts from this pipeline.
import { createHash } from 'node:crypto';
import { createReadStream, openAsBlob } from 'node:fs';
import { lstat, readFile, readdir } from 'node:fs/promises';

const env = process.env;
const tag = env.RELEASE_TAG;
const commit = env.RELEASE_SHA;

function Require(condition, message) {
    if (!condition) throw new Error(message);
}

Require(process.argv.length === 3 && process.argv[2] === 'github', 'Expected GitHub publication.');
Require(/^v(0|[1-9]\d*)\.(0|[1-9]\d*)\.(0|[1-9]\d*)$/.test(tag), 'Invalid release tag.');
const files = await readdir('dist');
const archive = files.find(name => name.endsWith('.zip'));
Require(archive && /^[a-z0-9]+(?:-[a-z0-9]+)*-[0-9]+\.[0-9]+\.[0-9]+\.zip$/.test(archive)
    && archive.endsWith(`-${tag.slice(1)}.zip`), 'Unexpected archive name.');
const project = JSON.parse(await readFile('composer.json', 'utf8'));
Require(archive === project.name.replace('/', '-') + '-' + tag.slice(1) + '.zip', 'Wrong Collector ID.');
const checksum = archive + '.sha256';
const sbom = archive.slice(0, -4) + '.cdx.json';
const names = [archive, checksum, sbom];
Require(files.length === 4 && [...names, 'tag-object'].every(name => files.includes(name)),
    'Unexpected release artifacts.');
const expected = new Map();
const manifest = createHash('sha256');
for (const name of files.sort()) {
    const path = 'dist/' + name;
    const info = await lstat(path);
    Require(info.isFile() && info.size > 0, 'Empty or invalid release file: ' + name);
    const hash = createHash('sha256');
    for await (const chunk of createReadStream(path)) hash.update(chunk);
    const hex = hash.digest('hex');
    manifest.update(hex + '  ' + path + '\n');
    if (names.includes(name)) expected.set(name, { size: info.size, digest: 'sha256:' + hex });
}
const archiveHash = expected.get(archive).digest.slice(7);
Require(await readFile('dist/' + checksum, 'utf8') === `${archiveHash}  ${archive}\n`, 'Checksum mismatch.');
const object = (await readFile('dist/tag-object', 'utf8')).trim();
Require(/^[0-9a-f]{40}$/.test(object) && /^[0-9a-f]{40}$/.test(commit), 'Missing revision evidence.');
const bom = JSON.parse(await readFile('dist/' + sbom, 'utf8'));
const product = bom.metadata?.component;
Require(bom.bomFormat === 'CycloneDX' && bom.specVersion === '1.7' && product?.type === 'application'
    && product.name + '-' + product.version + '.zip' === archive && product.version === tag.slice(1)
    && product.pedigree?.commits?.length === 1 && product.pedigree.commits[0].uid === commit
    && product.hashes?.length === 1 && product.hashes[0].alg === 'SHA-256'
    && product.hashes[0].content === archiveHash, 'SBOM does not match the release.');
Require(manifest.digest('hex') === env.RELEASE_DIGEST, 'Verified release artifacts changed.');

async function VerifyDownload(response, name) {
    Require(response.ok, 'Cannot retrieve retained artifact.');
    const hash = createHash('sha256');
    let size = 0;
    for await (const chunk of response.body) {
        size += chunk.length;
        hash.update(chunk);
    }
    const spec = expected.get(name);
    Require(spec.size === size && 'sha256:' + hash.digest('hex') === spec.digest, 'Retained artifact mismatch.');
}

const base = env.GITHUB_API_URL + '/repos/' + env.GITHUB_REPOSITORY;
Require(env.RELEASE_TOKEN, 'Missing publication credential.');
const auth = { Authorization: 'Bearer ' + env.RELEASE_TOKEN };
const normalize = text => typeof text === 'string' ? text.replaceAll('\r\n', '\n').trim() : '';
async function Request(url, method = 'GET', body, type = 'application/json') {
    const response = await fetch(url, { method, headers: { ...auth, 'Content-Type': type }, body, redirect: 'error' });
    Require(response.ok, `Release API ${method} failed (HTTP ${response.status}).`);
    return response.status === 204 ? null : response.json();
}

async function CheckTag() {
    const ref = await Request(base + '/git/ref/tags/' + tag);
    Require(ref.object.type === 'tag' && ref.object.sha === object, 'Remote tag changed.');
    const annotated = await Request(base + '/git/tags/' + object);
    Require(annotated.tag === tag && annotated.object.type === 'commit' && annotated.object.sha === commit,
        'Wrong tagged commit.');
}

await CheckTag();
// Only resume drafts for this exact revision. Never replace a different uploaded asset.
const releases = [];
for (let page = 1; ; page++) {
    const batch = await Request(base + '/releases?per_page=100&page=' + page);
    releases.push(...batch.filter(item => item.tag_name === tag));
    if (batch.length < 100) break;
}
Require(releases.length <= 1, 'Multiple releases for this tag.');
const draft = releases[0] ?? await Request(base + '/releases', 'POST', JSON.stringify({
    tag_name: tag, target_commitish: commit, name: tag, draft: true, generate_release_notes: true,
    body: await readFile('.github/release-notes.md', 'utf8').catch(error => {
        if (error.code !== 'ENOENT') throw error;
    }),
}));
async function VerifyAssets(item) {
    for (const asset of item.assets) {
        Require(Number.isSafeInteger(asset.id), 'Missing asset ID.');
        let response = await fetch(base + '/releases/assets/' + asset.id, {
            headers: { ...auth, Accept: 'application/octet-stream' }, redirect: 'manual',
        });
        if (response.status === 302) {
            // Storage URLs are signed. Never forward the repository credential.
            const location = new URL(response.headers.get('location'));
            Require(location.protocol === 'https:', 'Invalid asset redirect.');
            response = await fetch(location, { redirect: 'error' });
        }
        await VerifyDownload(response, asset.name);
    }
}
function CheckAsset(asset, name) {
    const spec = expected.get(name);
    Require(spec && asset.name === name && asset.state === 'uploaded'
        && asset.size === spec.size && asset.digest === spec.digest, 'Invalid release asset: ' + name);
}
function CheckRelease(item, complete) {
    Require(item.tag_name === tag && item.target_commitish === commit && item.id === draft.id
        && item.name === tag && normalize(item.body) === normalize(draft.body) && !item.prerelease && typeof item.draft === 'boolean', 'Release conflict.');
    const found = new Set();
    for (const asset of item.assets) {
        if (complete || asset.state !== 'starter' || !expected.has(asset.name)) CheckAsset(asset, asset.name);
        found.add(asset.name);
    }
    Require(found.size === item.assets.length && (!complete || found.size === expected.size),
        'Duplicate or missing assets.');
}
CheckRelease(draft, !draft.draft);
const endpoint = base + '/releases/' + draft.id;
if (draft.draft) {
    const upload = draft.upload_url.split('{')[0];
    for (const name of names) {
        const previous = draft.assets.find(asset => asset.name === name);
        if (previous?.state === 'uploaded') continue;
        if (previous) await Request(previous.url, 'DELETE');
        const asset = await Request(upload + '?name=' + encodeURIComponent(name), 'POST',
            await openAsBlob('dist/' + name), 'application/octet-stream');
        CheckAsset(asset, name);
    }
    const ready = await Request(endpoint);
    CheckRelease(ready, true);
    Require(ready.draft, 'Draft changed during publication.');
    await VerifyAssets(ready);
    await CheckTag();
    await Request(endpoint, 'PATCH', JSON.stringify({ draft: false }));
}
const final = await Request(endpoint);
CheckRelease(final, true);
await VerifyAssets(final);
Require(!final.draft && Number.isFinite(Date.parse(final.published_at)), 'Release not published.');
await CheckTag();
