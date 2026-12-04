'use strict';

/*
 * The request function against a fake GitHub API (no network): node --test deploy/vercel/tests
 * (tests/Feature/StaticSite/VercelFunctionTest.php runs it with the PHP suite).
 */

const assert = require('node:assert/strict');
const http = require('node:http');
const { after, before, beforeEach, test } = require('node:test');
const requests = require('../lib/requests.js');

const REPO = 'owner/gitchronicle-requests';

/** A GitHub API in memory: a few public repositories and the issues of the requests repository. */
const github = {
    repositories: {
        'octocat/hello-world': { full_name: 'octocat/Hello-World', html_url: 'https://github.com/octocat/Hello-World', private: false, fork: false, size: 10 },
        'octocat/spoon-knife': { full_name: 'octocat/Spoon-Knife', html_url: 'https://github.com/octocat/Spoon-Knife', private: false, fork: false, size: 20 },
        'someone/a-fork': { full_name: 'someone/a-fork', html_url: 'https://github.com/someone/a-fork', private: false, fork: true, size: 5 },
        'someone/secret': { full_name: 'someone/secret', html_url: 'https://github.com/someone/secret', private: true, fork: false, size: 5 },
        'someone/huge': { full_name: 'someone/huge', html_url: 'https://github.com/someone/huge', private: false, fork: false, size: 400 * 1024 },
        'a/one': { full_name: 'a/one', html_url: 'https://github.com/a/one', private: false, fork: false, size: 1 },
        'a/two': { full_name: 'a/two', html_url: 'https://github.com/a/two', private: false, fork: false, size: 1 },
        'a/three': { full_name: 'a/three', html_url: 'https://github.com/a/three', private: false, fork: false, size: 1 },
    },
    issues: [],
    calls: [],
};

let server;
let env;

function read(request) {
    return new Promise((resolve) => {
        const chunks = [];
        request.on('data', (chunk) => chunks.push(chunk));
        request.on('end', () => resolve(chunks.length ? JSON.parse(Buffer.concat(chunks).toString()) : null));
    });
}

before(async () => {
    server = http.createServer(async (request, response) => {
        const url = new URL(request.url, 'http://fake');
        const body = await read(request);
        const reply = (status, json) => {
            response.writeHead(status, { 'Content-Type': 'application/json' });
            response.end(JSON.stringify(json));
        };

        github.calls.push(`${request.method} ${url.pathname}`);
        assert.equal(request.headers.authorization, 'Bearer test-token');

        const issue = /^\/repos\/owner\/gitchronicle-requests\/issues\/(\d+)$/.exec(url.pathname);

        if (url.pathname === `/repos/${REPO}/issues` && request.method === 'GET') {
            const state = url.searchParams.get('state');

            return reply(200, github.issues.filter((item) => state === 'all' || item.state === state));
        }

        if (url.pathname === `/repos/${REPO}/issues` && request.method === 'POST') {
            const created = { number: github.issues.length + 1, title: body.title, body: body.body, state: 'open', labels: body.labels.map((name) => ({ name })) };
            github.issues.push(created);

            return reply(201, created);
        }

        if (issue) {
            const found = github.issues.find((item) => item.number === Number(issue[1]));

            if (!found) {
                return reply(404, { message: 'Not Found' });
            }

            if (request.method === 'PATCH') {
                Object.assign(found, body);
            }

            return reply(200, found);
        }

        const repository = /^\/repos\/([^/]+)\/([^/]+)$/.exec(url.pathname);

        if (repository && request.method === 'GET') {
            const found = github.repositories[`${repository[1]}/${repository[2]}`.toLowerCase()];

            return found ? reply(200, found) : reply(404, { message: 'Not Found' });
        }

        reply(404, { message: 'Not Found' });
    });

    await new Promise((resolve) => server.listen(0, '127.0.0.1', resolve));
});

after(() => server.close());

beforeEach(() => {
    github.issues = [];
    github.calls = [];
    env = {
        GITHUB_REQUESTS_TOKEN: 'test-token',
        GITHUB_REQUESTS_REPO: REPO,
        IP_HASH_SALT: 'salt',
        GITHUB_API_URL: `http://127.0.0.1:${server.address().port}`,
    };
});

const NOW = new Date('2026-12-04T12:00:00Z');

function post(body, { ip = '203.0.113.5', headers = {}, published = {}, now = NOW } = {}) {
    return requests.handleRequest(
        { method: 'POST', headers: { 'content-type': 'application/json', host: 'site.example', origin: 'https://site.example', ...headers }, body, ip },
        env,
        fetch,
        now,
        published,
    );
}

test('a link that is not a GitHub repository and a wrong email are refused before GitHub is asked', async () => {
    const answer = await post({ url: 'not a link', email: 'nope' });

    assert.equal(answer.status, 422);
    assert.deepEqual(answer.body.errors, { url: 'invalid_url', email: 'invalid_email' });
    assert.deepEqual(github.calls, []);
});

test('the honeypot pretends to work and creates nothing', async () => {
    const answer = await post({ url: 'octocat/hello-world', email: 'a@example.com', website: 'http://spam' });

    assert.equal(answer.status, 200);
    assert.equal(answer.body.ok, true);
    assert.equal(answer.body.status_url, null);
    assert.equal(github.issues.length, 0);
});

test('a missing, private, forked or too large repository is refused', async () => {
    for (const [url, code] of [['https://github.com/nobody/nothing', 'not_found'], ['someone/secret', 'not_found'], ['someone/a-fork', 'fork'], ['github.com/someone/huge', 'too_large']]) {
        const answer = await post({ url, email: 'a@example.com' });

        assert.equal(answer.status, 422, url);
        assert.equal(answer.body.errors.url, code, url);
    }

    assert.equal(github.issues.length, 0);
});

test('a request becomes an issue with the request labels and the JSON block, and answers its status link', async () => {
    const answer = await post({ url: 'https://github.com/octocat/hello-world', email: ' Someone@Example.com ', note: 'please', language: 'ro', extra: 'ignored' });

    assert.equal(answer.status, 201);
    assert.equal(github.issues.length, 1);

    const issue = github.issues[0];
    const data = requests.readBody(issue.body);

    assert.equal(issue.title, 'octocat/Hello-World');
    assert.deepEqual(issue.labels.map((label) => label.name), ['request', 'received']);
    assert.equal(data.url, 'https://github.com/octocat/Hello-World');
    assert.match(data.token, /^[a-f0-9]{32}$/);
    assert.equal(data.requesters.length, 1);
    assert.deepEqual(Object.keys(data.requesters[0]).sort(), ['created_at', 'email', 'ip_hash', 'language', 'note']);
    assert.equal(data.requesters[0].email, 'someone@example.com');
    assert.equal(data.requesters[0].language, 'ro');
    assert.notEqual(data.requesters[0].ip_hash, '203.0.113.5');
    assert.doesNotMatch(issue.body, /203\.0\.113\.5|ignored/);
    assert.equal(answer.body.status_url, `/request/?id=1&token=${data.token}`);
});

test('a second request for an open repository joins it instead of opening another issue', async () => {
    const first = await post({ url: 'octocat/hello-world', email: 'a@example.com' });
    const second = await post({ url: 'https://github.com/OCTOCAT/hello-world', email: 'b@example.com' }, { ip: '198.51.100.7' });

    assert.equal(github.issues.length, 1);
    assert.equal(second.body.joined, true);
    assert.equal(second.body.id, first.body.id);
    assert.equal(second.body.token, first.body.token);
    assert.deepEqual(requests.readBody(github.issues[0].body).requesters.map((requester) => requester.email), ['a@example.com', 'b@example.com']);
});

test('a repository already published opens its pages', async () => {
    const answer = await post({ url: 'octocat/Spoon-Knife', email: 'a@example.com' }, { published: { 'octocat/spoon-knife': '/repositories/4' } });

    assert.equal(answer.body.published, '/repositories/4');
    assert.equal(github.issues.length, 0);
});

test('one email address may ask twice a day', async () => {
    await post({ url: 'a/one', email: 'same@example.com' }, { ip: '1.1.1.1' });
    await post({ url: 'a/two', email: 'same@example.com' }, { ip: '2.2.2.2' });
    const third = await post({ url: 'a/three', email: 'same@example.com' }, { ip: '3.3.3.3' });

    assert.equal(third.status, 429);
    assert.deepEqual(third.body.errors, { email: 'limit_email' });
});

test('one visitor (IP) may ask twice a day', async () => {
    await post({ url: 'a/one', email: 'one@example.com' });
    await post({ url: 'a/two', email: 'two@example.com' });
    const third = await post({ url: 'a/three', email: 'three@example.com' });

    assert.equal(third.status, 429);
    assert.deepEqual(third.body.errors, { url: 'limit_ip' });
});

test('the whole site takes a limited number of requests a day, and yesterday does not count', async () => {
    env.REQUESTS_PER_DAY = '2';

    await post({ url: 'a/one', email: 'one@example.com' }, { ip: '1.1.1.1', now: new Date('2026-12-03T10:00:00Z') });
    await post({ url: 'a/two', email: 'two@example.com' }, { ip: '2.2.2.2' });
    const allowed = await post({ url: 'a/three', email: 'three@example.com' }, { ip: '3.3.3.3' });
    const refused = await post({ url: 'octocat/hello-world', email: 'four@example.com' }, { ip: '4.4.4.4' });

    assert.equal(allowed.status, 201);
    assert.equal(refused.status, 429);
    assert.deepEqual(refused.body.errors, { url: 'limit_site' });
});

test('another site cannot post the form, and nothing works before the owner sets the variables', async () => {
    assert.equal((await post({ url: 'a/one', email: 'a@example.com' }, { headers: { origin: 'https://evil.example' } })).status, 403);
    assert.equal((await post({ url: 'a/one', email: 'a@example.com' }, { headers: { 'content-type': 'application/x-www-form-urlencoded' } })).status, 403);

    delete env.GITHUB_REQUESTS_TOKEN;
    assert.equal((await post({ url: 'a/one', email: 'a@example.com' })).body.errors.form, 'not_configured');
});

test('the status tells the state and the name with the right token only, and the link once published', async () => {
    const created = await post({ url: 'octocat/hello-world', email: 'a@example.com' });
    const { id, token } = created.body;

    const waiting = await requests.handleStatus({ id: String(id), token }, env, fetch);
    assert.deepEqual(waiting.body, { ok: true, state: 'received', full_name: 'octocat/Hello-World', link: null });
    assert.doesNotMatch(JSON.stringify(waiting.body), /example\.com/);

    assert.equal((await requests.handleStatus({ id: String(id), token: 'f'.repeat(32) }, env, fetch)).status, 404);
    assert.equal((await requests.handleStatus({ id: String(id) }, env, fetch)).status, 404);
    assert.equal((await requests.handleStatus({ id: '99', token }, env, fetch)).status, 404);

    const issue = github.issues[0];
    issue.labels = [{ name: 'request' }, { name: 'published' }];
    issue.body = requests.writeBody({ ...requests.readBody(issue.body), published_path: '/repositories/9' });

    const published = await requests.handleStatus({ id: String(id), token }, env, fetch);
    assert.equal(published.body.state, 'published');
    assert.equal(published.body.link, '/repositories/9');
});

test('links in every usual shape name the same repository', () => {
    for (const input of ['https://github.com/octocat/Hello-World', 'github.com/octocat/Hello-World/', 'octocat/Hello-World', 'https://www.github.com/octocat/Hello-World.git', 'https://github.com/octocat/Hello-World/tree/main/src']) {
        assert.deepEqual(requests.parseRepository(input), { owner: 'octocat', name: 'Hello-World' }, input);
    }

    for (const input of ['', 'octocat', 'https://gitlab.com/a/b', 'octocat/..', '../../etc/passwd']) {
        assert.equal(requests.parseRepository(input), null, input);
    }
});
