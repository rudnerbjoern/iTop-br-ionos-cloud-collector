// Offline contract tests for the actual CI entry points. No credentials, remote calls or Git changes.
import { test } from 'node:test';
import assert from 'node:assert/strict';
import { createHash } from 'node:crypto';
import { mkdir, mkdtemp, rm, writeFile } from 'node:fs/promises';
import { join } from 'node:path';

const tag = 'v1.2.3';
const head = 'a'.repeat(40), commit = 'b'.repeat(40), object = 'c'.repeat(40);
const merge = '2025-01-02T10:00:00Z';
const sha256 = value => createHash('sha256').update(value).digest('hex');
const zip = 'sample-project-1.2.3.zip', checksum = zip + '.sha256';
const files = { [zip]: 'fixture', [checksum]: sha256('fixture') + '  ' + zip + '\n' };
const sbom = 'sample-project-1.2.3.cdx.json';
files[sbom] = JSON.stringify({
    bomFormat: 'CycloneDX', specVersion: '1.7',
    metadata: { component: {
        type: 'application', name: 'sample-project', version: '1.2.3',
        pedigree: { commits: [{ uid: commit }] },
        hashes: [{ alg: 'SHA-256', content: sha256(files[zip]) }],
    } },
});
const artifacts = { ...files, 'tag-object': object };
const manifest = sha256(Object.keys(artifacts).sort().map(name =>
    sha256(artifacts[name]) + '  dist/' + name + '\n').join(''));
const assets = Object.entries(files).map(([name, value], id) => ({
    id: id + 1,
    name, state: 'uploaded', size: value.length, digest: 'sha256:' + sha256(value),
}));

await mkdir('.tmp', { recursive: true });

async function Fixture(scenario) {
    const original = { cwd: process.cwd(), env: process.env, args: process.argv, fetch: globalThis.fetch };
    const dir = await mkdtemp(join(original.cwd, '.tmp', 'release-'));
    const calls = [];
    const api = {
        ['/git/tags/' + object]: { tag, object: { type: 'commit', sha: commit } },
    };
    const full = ['published', 'changed history'].includes(scenario);
    const release = {
        id: 5, tag_name: tag, target_commitish: commit, name: tag, prerelease: false, draft: !full,
        body: 'Install\n\nChanges', published_at: full ? merge : null,
        assets: full ? assets : scenario === 'resume' ? assets.slice(0, 1) : [],
        upload_url: 'https://example.invalid/upload{?name}',
    };
    if (scenario === 'interrupted') release.assets = [{ name: zip, state: 'starter', url: 'https://example.invalid/upload' }];
    if (scenario === 'changed history') release.body = 'Install\n\nOriginal notes';
    if (scenario === 'wrong name') release.name = 'wrong';
    if (scenario === 'corrupt') release.assets = [{ ...assets[0], size: 1 }];
    let exists = !['new', 'broken upload', 'lost response', 'missing', 'tag changed'].includes(scenario);
    let checked = 0;
    try {
        process.chdir(dir);
        process.env = {
            RELEASE_TAG: tag, RELEASE_SHA: commit, RELEASE_DIGEST: manifest,
            GITHUB_API_URL: 'https://example.invalid', GITHUB_REPOSITORY: 'team/demo', RELEASE_TOKEN: 'fixture',
        };
        await mkdir('dist');
        await mkdir('.github');
        await writeFile('.github/release-notes.md', 'Install\n');
        const id = scenario === 'wrong ID' ? 'different' : 'sample-project';
        await writeFile('composer.json', JSON.stringify({ name: id.replace('-', '/') }));
        for (const [name, data] of Object.entries(files)) await writeFile('dist/' + name, data);
        await writeFile('dist/tag-object', object);
        if (scenario === 'bad checksum') await writeFile('dist/' + checksum, 'wrong');
        if (scenario === 'wrong SBOM') await writeFile('dist/' + sbom, files[sbom].replace(commit, head));
        if (scenario === 'modified SBOM') await writeFile('dist/' + sbom, files[sbom] + ' ');
        if (scenario === 'missing SBOM') await rm('dist/' + sbom);
        globalThis.fetch = async (address, options = {}) => {
            const url = new URL(address);
            const key = url.pathname.replace(/^\/repos\/team\/demo/, '');
            const method = options.method ?? 'GET';
            calls.push(method + ' ' + key);
            if (url.host === 'storage.invalid') {
                assert.equal(options.headers, undefined);
                return new Response(files[sbom]);
            }
            assert.equal(url.host, 'example.invalid');
            if (key.startsWith('/releases/assets/')) {
                assert.equal(options.redirect, 'manual');
                const asset = assets.find(item => key === '/releases/assets/' + item.id);
                if (asset.name === sbom) {
                    if (scenario === 'bad download') return new Response('corrupt');
                    return Response.redirect('https://storage.invalid/file', 302);
                }
                return new Response(files[asset.name]);
            }
            assert.equal(options.redirect, 'error');
            if (method === 'GET' && Object.hasOwn(api, key)) return Response.json(api[key]);
            if (key === '/git/ref/tags/' + tag) {
                checked++;
                const target = scenario === 'wrong tag' || (scenario === 'tag changed' && checked > 1) ? head : object;
                return Response.json({ object: { type: 'tag', sha: target }, target, protected: true, commit: { id: commit } });
            }
            if (key === '/releases' && method === 'GET') return Response.json(exists ? [release] : []);
            if (key === '/releases' && method === 'POST') {
                const input = JSON.parse(options.body);
                assert.equal(input.tag_name, tag);
                assert.equal(input.generate_release_notes, true);
                assert.equal(input.body, 'Install\n');
                exists = true;
                if (scenario === 'lost response') throw new Error('Connection interrupted.');
                return Response.json(release);
            }
            if (key === '/upload' && method === 'DELETE') {
                assert.equal(release.draft, true);
                assert.equal(release.assets[0].state, 'starter');
                release.assets.shift();
                return new Response(null, { status: 204 });
            }
            if (key === '/upload' && method === 'POST') {
                const asset = { ...assets.find(item => item.name === url.searchParams.get('name')) };
                assert.equal(await options.body.text(), files[asset.name]);
                if (scenario === 'broken upload') asset.digest = 'wrong';
                release.assets.push(asset);
                return Response.json(asset);
            }
            if (key === '/releases/5') {
                if (scenario === 'notes changed') release.body = 'Changed';
                if (method === 'PATCH') Object.assign(release, { draft: false, published_at: merge });
                return Response.json(release);
            }
            throw new Error('Unexpected request ' + method + ' ' + key);
        };
        process.argv = [original.args[0], 'publish', 'github'];
        const entry = new URL('./publish-release.mjs', import.meta.url);
        entry.searchParams.set('case', scenario);
        if (scenario === 'lost response') {
            await assert.rejects(import(entry.href), /Connection interrupted/);
            entry.searchParams.set('retry', 'true');
        }
        await import(entry.href);
        if (scenario === 'lost response') assert.equal(calls.filter(call => call === 'POST /releases').length, 1);
        assert.ok(checked >= 2);
        if (scenario === 'resume') assert.equal(calls.filter(call => call === 'POST /upload').length, 2);
        if (scenario === 'interrupted') assert.equal(calls.filter(call => call === 'DELETE /upload').length, 1);
        if (full) assert.ok(calls.every(call => call.startsWith('GET ')));
        assert.equal(release.draft, false);
    } finally {
        process.chdir(original.cwd);
        process.env = original.env;
        process.argv = original.args;
        globalThis.fetch = original.fetch;
        await rm(dir, { recursive: true, force: true });
        if (scenario === 'tag changed' || scenario === 'broken upload' || scenario === 'notes changed' || scenario === 'corrupt' || scenario === 'bad download') {
            assert.ok(!calls.includes('PATCH /releases/5'));
        }
    }
}

for (const scenario of ['new', 'published', 'lost response', 'resume', 'interrupted', 'changed history']) {
    test('publish ' + scenario, () => Fixture(scenario));
}
for (const [scenario, message] of Object.entries({
    'wrong ID': /Wrong Collector ID/, 'bad checksum': /Checksum mismatch/, 'wrong tag': /Remote tag changed/,
    'tag changed': /Remote tag changed/, 'wrong name': /conflict/i, corrupt: /asset/,
    'wrong SBOM': /SBOM does not match/, 'modified SBOM': /artifacts changed/,
    'missing SBOM': /Unexpected release artifacts/, 'bad download': /Retained artifact mismatch/,
    'broken upload': /asset/, 'notes changed': /conflict/i,
})) {
    test('reject ' + scenario, () => assert.rejects(Fixture(scenario), message));
}
