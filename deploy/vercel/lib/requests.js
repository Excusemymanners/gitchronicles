'use strict';

/*
 * The request form of the static GitChronicle site, on Vercel. Plain Node, no dependencies: the GitHub REST API
 * through fetch().
 *
 * A request is an Issue of the owner's PRIVATE repository (GITHUB_REQUESTS_REPO). GitHub itself emails the owner
 * about every new issue: that is the notification, so no mail credentials live on Vercel. The issue:
 *
 * - title: "owner/name" of the requested repository;
 * - labels: "request" and the state: received -> claimed -> processing -> published | failed (the owner's computer
 *   moves it, see app/Sync/IssueRequests.php);
 * - body: one fenced JSON block written here (the repository, a random status token, the people who asked, each
 *   with email, language, note, a salted hash of the IP and the time). Nothing else from the visitor is kept.
 *
 * The functions here take everything they need as arguments (env, fetch, now), so the tests run them against a
 * fake GitHub API (deploy/vercel/tests).
 */

const crypto = require('node:crypto');

const STATES = ['received', 'claimed', 'processing', 'published', 'failed'];
const DAY_MS = 24 * 60 * 60 * 1000;
const MAX_NOTE = 500;

/** The settings, from the Vercel environment variables the owner typed. */
function settings(env) {
    const number = (value, fallback) => (Number.isInteger(Number(value)) && value !== undefined && value !== '' ? Number(value) : fallback);

    return {
        token: env.GITHUB_REQUESTS_TOKEN || '',
        repo: env.GITHUB_REQUESTS_REPO || '',
        salt: env.IP_HASH_SALT || '',
        api: (env.GITHUB_API_URL || 'https://api.github.com').replace(/\/+$/, ''),
        perDay: number(env.REQUESTS_PER_DAY, 5),
        perEmail: number(env.REQUESTS_PER_EMAIL_PER_DAY, 2),
        perIp: number(env.REQUESTS_PER_IP_PER_DAY, 2),
        maxRepoMb: number(env.REQUEST_MAX_REPO_MB, 300),
    };
}

/** "owner/name" from a GitHub link, "github.com/owner/name" or "owner/name"; null when it is not one. */
function parseRepository(input) {
    const text = String(input || '').trim().replace(/^https?:\/\//i, '').replace(/^(www\.)?github\.com\//i, '');
    const match = /^([A-Za-z0-9](?:[A-Za-z0-9-]{0,38}))\/([A-Za-z0-9._-]{1,100}?)(?:\.git)?\/?(?:[/?#].*)?$/.exec(text);

    if (match === null || match[2] === '.' || match[2] === '..') {
        return null;
    }

    return { owner: match[1], name: match[2] };
}

function isEmail(value) {
    return typeof value === 'string' && value.length <= 254 && /^[^\s@]+@[^\s@]+\.[^\s@]+$/.test(value);
}

/** The JSON block of an issue body, or null. */
function readBody(body) {
    const match = /```json\s*([\s\S]*?)```/.exec(String(body || ''));

    if (match === null) {
        return null;
    }

    try {
        return JSON.parse(match[1]);
    } catch {
        return null;
    }
}

function writeBody(data) {
    return `A repository request from the GitChronicle site. The owner's computer handles it; do not edit the block below.\n\n\`\`\`json\n${JSON.stringify(data, null, 2)}\n\`\`\`\n`;
}

/** The state label of an issue ("received" when it has none). */
function stateOf(issue) {
    const names = (issue.labels || []).map((label) => (typeof label === 'string' ? label : label.name));

    return STATES.slice().reverse().find((state) => names.includes(state)) || 'received';
}

function hashIp(ip, salt) {
    return crypto.createHash('sha256').update(`${salt}|${ip}`).digest('hex').slice(0, 32);
}

/** One call to the GitHub API with the requests token. */
async function github(config, fetchImpl, method, path, body) {
    const response = await fetchImpl(`${config.api}${path}`, {
        method,
        headers: {
            Accept: 'application/vnd.github+json',
            Authorization: `Bearer ${config.token}`,
            'X-GitHub-Api-Version': '2022-11-28',
            'User-Agent': 'gitchronicle-requests',
            ...(body === undefined ? {} : { 'Content-Type': 'application/json' }),
        },
        body: body === undefined ? undefined : JSON.stringify(body),
    });
    const text = await response.text();
    let json = null;

    try {
        json = text === '' ? null : JSON.parse(text);
    } catch {
        json = null;
    }

    return { status: response.status, json };
}

/** The request issues touched in the last 24 hours (open and closed), newest first. */
async function recentIssues(config, fetchImpl, now) {
    const since = new Date(now.getTime() - DAY_MS).toISOString();
    const answer = await github(config, fetchImpl, 'GET', `/repos/${config.repo}/issues?labels=request&state=all&since=${encodeURIComponent(since)}&per_page=100`);

    if (answer.status !== 200 || !Array.isArray(answer.json)) {
        throw new Error(`GitHub answered ${answer.status} listing the requests.`);
    }

    return answer.json.filter((issue) => !issue.pull_request);
}

/**
 * The daily limits, counted on the people who asked in the last 24 hours (a joined request counts too):
 * the whole site, one email address, one IP (by its salted hash). Returns the field and the reason, or null.
 */
function limitReached(config, issues, email, ipHash, now) {
    const since = now.getTime() - DAY_MS;
    const requesters = issues
        .flatMap((issue) => (readBody(issue.body) || {}).requesters || [])
        .filter((requester) => Date.parse(requester.created_at) >= since);

    if (requesters.length >= config.perDay) {
        return { field: 'url', code: 'limit_site' };
    }

    if (requesters.filter((requester) => requester.ip_hash === ipHash).length >= config.perIp) {
        return { field: 'url', code: 'limit_ip' };
    }

    if (requesters.filter((requester) => requester.email === email).length >= config.perEmail) {
        return { field: 'email', code: 'limit_email' };
    }

    return null;
}

/** Ask GitHub about the requested repository: it must exist, be public, not be a fork and not be too big. */
async function checkRepository(config, fetchImpl, repository) {
    let answer;

    try {
        answer = await github(config, fetchImpl, 'GET', `/repos/${encodeURIComponent(repository.owner)}/${encodeURIComponent(repository.name)}`);
    } catch {
        return { error: 'github_unavailable' };
    }

    if (answer.status === 404 || (answer.status === 200 && answer.json.private)) {
        return { error: 'not_found' };
    }

    if (answer.status !== 200) {
        return { error: 'github_unavailable' };
    }

    if (answer.json.fork) {
        return { error: 'fork' };
    }

    if (config.maxRepoMb > 0 && Number(answer.json.size || 0) > config.maxRepoMb * 1024) {
        return { error: 'too_large' };
    }

    return { fullName: answer.json.full_name, url: answer.json.html_url };
}

function json(status, body) {
    return { status, body };
}

/**
 * POST /api/request. `input`: { method, headers (lower-case names), body (parsed JSON), ip }.
 * `published`: "owner/name" (lower case) => the path of its pages on this site, written by the export.
 * Answers { ok: true, id, token, status_url } or { ok: true, published: path } or { ok: false, errors: { field: code } }.
 */
async function handleRequest(input, env, fetchImpl, now = new Date(), published = {}) {
    const config = settings(env);

    if (input.method !== 'POST') {
        return json(405, { ok: false, errors: { form: 'method' } });
    }

    if (!sameOrigin(input.headers)) {
        return json(403, { ok: false, errors: { form: 'origin' } });
    }

    if (config.token === '' || config.repo === '' || config.salt === '') {
        return json(503, { ok: false, errors: { form: 'not_configured' } });
    }

    const body = input.body && typeof input.body === 'object' ? input.body : {};

    // The honeypot: only a bot fills the hidden "website" field. It is told everything worked; nothing is created.
    if (typeof body.website === 'string' && body.website.trim() !== '') {
        return json(200, { ok: true, id: null, token: null, status_url: null });
    }

    const repository = parseRepository(body.url);
    const email = String(body.email || '').trim().toLowerCase();
    const note = typeof body.note === 'string' ? body.note.trim().slice(0, MAX_NOTE) : '';
    const language = body.language === 'ro' ? 'ro' : 'en';
    const errors = {};

    if (repository === null) {
        errors.url = 'invalid_url';
    }

    if (!isEmail(email)) {
        errors.email = 'invalid_email';
    }

    if (Object.keys(errors).length > 0) {
        return json(422, { ok: false, errors });
    }

    const already = published[`${repository.owner}/${repository.name}`.toLowerCase()];

    if (already) {
        return json(200, { ok: true, published: already });
    }

    const ipHash = hashIp(input.ip || 'unknown', config.salt);
    let issues;

    try {
        issues = await recentIssues(config, fetchImpl, now);
    } catch {
        return json(503, { ok: false, errors: { form: 'github_unavailable' } });
    }

    const limit = limitReached(config, issues, email, ipHash, now);

    if (limit !== null) {
        return json(429, { ok: false, errors: { [limit.field]: limit.code } });
    }

    const facts = await checkRepository(config, fetchImpl, repository);

    if (facts.error) {
        return json(facts.error === 'github_unavailable' ? 503 : 422, { ok: false, errors: { url: facts.error } });
    }

    const publishedNow = published[facts.fullName.toLowerCase()];

    if (publishedNow) {
        return json(200, { ok: true, published: publishedNow });
    }

    const requester = { email, language, note: note === '' ? null : note, ip_hash: ipHash, created_at: now.toISOString() };
    const open = await openIssueFor(config, fetchImpl, facts.fullName);

    if (open === undefined) {
        return json(503, { ok: false, errors: { form: 'github_unavailable' } });
    }

    if (open !== null) {
        // Someone asked for it already and it is not finished: add this person to it (no comment, no new issue).
        const data = readBody(open.body) || { url: facts.url, full_name: facts.fullName, token: randomToken(), requesters: [] };
        data.requesters = [...(data.requesters || []), requester];
        const update = await github(config, fetchImpl, 'PATCH', `/repos/${config.repo}/issues/${open.number}`, { body: writeBody(data) });

        if (update.status !== 200) {
            return json(503, { ok: false, errors: { form: 'github_unavailable' } });
        }

        return json(200, { ok: true, joined: true, id: open.number, token: data.token, status_url: statusUrl(open.number, data.token) });
    }

    const data = { url: facts.url, full_name: facts.fullName, token: randomToken(), created_at: now.toISOString(), requesters: [requester] };
    const created = await github(config, fetchImpl, 'POST', `/repos/${config.repo}/issues`, {
        title: facts.fullName,
        body: writeBody(data),
        labels: ['request', 'received'],
    });

    if (created.status !== 201) {
        return json(503, { ok: false, errors: { form: 'github_unavailable' } });
    }

    return json(201, { ok: true, joined: false, id: created.json.number, token: data.token, status_url: statusUrl(created.json.number, data.token) });
}

/** The open request issue for a repository (null when there is none, undefined when GitHub cannot be asked). */
async function openIssueFor(config, fetchImpl, fullName) {
    const answer = await github(config, fetchImpl, 'GET', `/repos/${config.repo}/issues?labels=request&state=open&per_page=100`);

    if (answer.status !== 200 || !Array.isArray(answer.json)) {
        return undefined;
    }

    return answer.json.find((issue) => !issue.pull_request && String(issue.title).toLowerCase() === fullName.toLowerCase() && ['received', 'claimed', 'processing'].includes(stateOf(issue))) || null;
}

/**
 * GET /api/status?id=&token=. Only the state, the repository's name and, when published, the path of its pages:
 * never an email or a note. A wrong token answers exactly like a missing request.
 */
async function handleStatus(query, env, fetchImpl) {
    const config = settings(env);
    const id = Number(query.id);
    const token = String(query.token || '');

    if (!Number.isInteger(id) || id <= 0 || !/^[a-f0-9]{32}$/.test(token)) {
        return json(404, { ok: false, error: 'not_found' });
    }

    if (config.token === '' || config.repo === '') {
        return json(503, { ok: false, error: 'not_configured' });
    }

    let answer;

    try {
        answer = await github(config, fetchImpl, 'GET', `/repos/${config.repo}/issues/${id}`);
    } catch {
        return json(503, { ok: false, error: 'github_unavailable' });
    }

    if (answer.status === 404) {
        return json(404, { ok: false, error: 'not_found' });
    }

    if (answer.status !== 200) {
        return json(503, { ok: false, error: 'github_unavailable' });
    }

    const data = readBody(answer.json.body);

    if (data === null || typeof data.token !== 'string' || data.token.length !== token.length || !crypto.timingSafeEqual(Buffer.from(data.token), Buffer.from(token))) {
        return json(404, { ok: false, error: 'not_found' });
    }

    const state = stateOf(answer.json);

    return json(200, {
        ok: true,
        state,
        full_name: data.full_name,
        link: state === 'published' && typeof data.published_path === 'string' ? data.published_path : null,
    });
}

function randomToken() {
    return crypto.randomBytes(16).toString('hex');
}

function statusUrl(id, token) {
    return `/request/?id=${id}&token=${token}`;
}

/**
 * Same origin only: a browser sends Origin with a POST; it must name this host. A request without Origin (curl)
 * still needs the JSON content type, which a form of another site cannot send without a CORS preflight.
 */
function sameOrigin(headers) {
    const contentType = String(headers['content-type'] || '');

    if (!contentType.startsWith('application/json')) {
        return false;
    }

    const origin = headers.origin;

    if (origin === undefined) {
        return true;
    }

    try {
        const host = String(headers['x-forwarded-host'] || headers.host || '');

        return new URL(origin).host === host;
    } catch {
        return false;
    }
}

/** The client's IP as Vercel passes it. */
function clientIp(headers, socketAddress) {
    const forwarded = String(headers['x-forwarded-for'] || '').split(',')[0].trim();

    return forwarded || String(headers['x-real-ip'] || '') || socketAddress || 'unknown';
}

/** Read a JSON body of at most 10 KB from a Node request. */
function readJson(request) {
    return new Promise((resolve) => {
        let size = 0;
        const chunks = [];

        request.on('data', (chunk) => {
            size += chunk.length;

            if (size <= 10240) {
                chunks.push(chunk);
            }
        });
        request.on('end', () => {
            if (size > 10240) {
                resolve(null);

                return;
            }

            try {
                resolve(JSON.parse(Buffer.concat(chunks).toString('utf8') || 'null'));
            } catch {
                resolve(null);
            }
        });
        request.on('error', () => resolve(null));
    });
}

/** The repositories this deployment publishes ("owner/name" => path), written next to the function by the export. */
function loadPublished(folder) {
    try {
        return JSON.parse(require('node:fs').readFileSync(require('node:path').join(folder, 'published.json'), 'utf8'));
    } catch {
        return {};
    }
}

function send(response, answer) {
    response.statusCode = answer.status;
    response.setHeader('Content-Type', 'application/json; charset=utf-8');
    response.setHeader('Cache-Control', 'no-store');
    response.end(JSON.stringify(answer.body));
}

module.exports = {
    STATES,
    settings,
    parseRepository,
    readBody,
    writeBody,
    stateOf,
    hashIp,
    handleRequest,
    handleStatus,
    clientIp,
    readJson,
    loadPublished,
    send,
};
