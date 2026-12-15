// Publish only verified artifacts from this pipeline.
import { createHash } from 'node:crypto';
import { createReadStream, openAsBlob } from 'node:fs';
import { readFile, readdir } from 'node:fs/promises';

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
Require(files.length === 3 && files.includes(checksum) && files.includes('tag-object'), 'Unexpected release artifacts.');
const digest = createHash('sha256');
for await (const chunk of createReadStream('dist/' + archive)) digest.update(chunk);
const archiveHash = digest.digest('hex');
Require(await readFile('dist/' + checksum, 'utf8') === `${archiveHash}  ${archive}\n`, 'Checksum mismatch.');
const object = (await readFile('dist/tag-object', 'utf8')).trim();
Require(/^[0-9a-f]{40}$/.test(object) && /^[0-9a-f]{40}$/.test(commit), 'Missing revision evidence.');

const base = env.GITHUB_API_URL + '/repos/' + env.GITHUB_REPOSITORY;
Require(env.RELEASE_TOKEN, 'Missing publication credential.');
const auth = { Authorization: 'Bearer ' + env.RELEASE_TOKEN };
const names = [archive, checksum];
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
const expected = new Map();
for (const name of names) {
    const file = await openAsBlob('dist/' + name);
    const hash = name === archive ? archiveHash : createHash('sha256').update(await file.bytes()).digest('hex');
    expected.set(name, { size: file.size, digest: 'sha256:' + hash });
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
    for (const name of expected.keys()) {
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
    await CheckTag();
    await Request(endpoint, 'PATCH', JSON.stringify({ draft: false }));
}
const final = await Request(endpoint);
CheckRelease(final, true);
Require(!final.draft && Number.isFinite(Date.parse(final.published_at)), 'Release not published.');
await CheckTag();
