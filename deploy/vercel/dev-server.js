'use strict';

/*
 * A tiny local stand-in for Vercel, to try the exported site on this computer without an account:
 *
 *     node deploy/vercel/dev-server.js storage/app/static-site/.vercel/output 8064
 *
 * It follows the same rules as the exported config.json: a redirect route (the old numeric addresses) answers with its
 * status and Location; a file is served as it is; a page path serves its index.html; /api/<name> runs the function of
 * functions/api/<name>.func; anything else is 404.html with status 404.
 * The functions read their settings from this process's environment (GITHUB_REQUESTS_TOKEN, GITHUB_REQUESTS_REPO,
 * IP_HASH_SALT and, for a fake GitHub, GITHUB_API_URL). Plain Node, no dependencies.
 */

const fs = require('node:fs');
const http = require('node:http');
const path = require('node:path');

const output = path.resolve(process.argv[2] || 'storage/app/static-site/.vercel/output');
const port = Number(process.argv[3] || 8064);
const root = path.join(output, 'static');

/** The redirect routes of config.json ({src, status, headers.Location}), in their order. */
const redirects = (() => {
    try {
        const config = JSON.parse(fs.readFileSync(path.join(output, 'config.json'), 'utf8'));

        return (config.routes || []).filter((route) => route.src && route.status >= 300 && route.status < 400 && route.headers && route.headers.Location);
    } catch {
        return [];
    }
})();

/** The answer of the first redirect route that matches the path, with the query string kept, or null. */
function redirectFor(url) {
    for (const route of redirects) {
        const match = new RegExp(route.src).exec(url.pathname);

        if (match) {
            const location = route.headers.Location.replace(/\$(\d)/g, (_, index) => match[Number(index)] || '');

            return { status: route.status, location: location + url.search };
        }
    }

    return null;
}

const TYPES = {
    '.html': 'text/html; charset=utf-8',
    '.js': 'text/javascript; charset=utf-8',
    '.css': 'text/css; charset=utf-8',
    '.json': 'application/json; charset=utf-8',
    '.svg': 'image/svg+xml',
    '.png': 'image/png',
    '.jpg': 'image/jpeg',
    '.jpeg': 'image/jpeg',
    '.gif': 'image/gif',
    '.webp': 'image/webp',
    '.ico': 'image/x-icon',
    '.woff2': 'font/woff2',
    '.mp4': 'video/mp4',
    '.vtt': 'text/vtt; charset=utf-8',
    '.pdf': 'application/pdf',
    '.pptx': 'application/vnd.openxmlformats-officedocument.presentationml.presentation',
    '.md': 'text/markdown; charset=utf-8',
    '.zip': 'application/zip',
    '.txt': 'text/plain; charset=utf-8',
};

/** The file a path names inside the site, or null (never outside the site folder). */
function fileFor(urlPath) {
    const candidates = [urlPath, path.posix.join(urlPath, 'index.html')];

    for (const candidate of candidates) {
        const file = path.join(root, decodeURIComponent(candidate));

        if (file.startsWith(root) && fs.existsSync(file) && fs.statSync(file).isFile()) {
            return file;
        }
    }

    return null;
}

/** Serve a file, with byte ranges (a video player asks for them). */
function serveFile(request, response, file, status = 200) {
    const size = fs.statSync(file).size;
    const type = TYPES[path.extname(file).toLowerCase()] || 'application/octet-stream';
    const range = /^bytes=(\d*)-(\d*)$/.exec(request.headers.range || '');

    if (range && status === 200 && (range[1] !== '' || range[2] !== '')) {
        const start = range[1] === '' ? Math.max(0, size - Number(range[2])) : Number(range[1]);
        const end = range[1] !== '' && range[2] !== '' ? Math.min(Number(range[2]), size - 1) : size - 1;

        response.writeHead(206, { 'Content-Type': type, 'Content-Range': `bytes ${start}-${end}/${size}`, 'Content-Length': end - start + 1, 'Accept-Ranges': 'bytes' });
        fs.createReadStream(file, { start, end }).pipe(response);

        return;
    }

    response.writeHead(status, { 'Content-Type': type, 'Content-Length': size, 'Accept-Ranges': 'bytes' });
    fs.createReadStream(file).pipe(response);
}

const server = http.createServer(async (request, response) => {
    const url = new URL(request.url, `http://${request.headers.host}`);
    const api = /^\/api\/([a-z-]+)\/?$/.exec(url.pathname);

    if (api) {
        const handler = path.join(output, 'functions', 'api', `${api[1]}.func`, 'api', `${api[1]}.js`);

        if (!fs.existsSync(handler)) {
            response.writeHead(404, { 'Content-Type': 'application/json' });
            response.end('{"ok":false}');

            return;
        }

        try {
            await require(handler)(request, response);
        } catch (error) {
            console.error(error);
            response.writeHead(500, { 'Content-Type': 'application/json' });
            response.end('{"ok":false}');
        }

        return;
    }

    const redirect = redirectFor(url);

    if (redirect !== null) {
        response.writeHead(redirect.status, { Location: redirect.location });
        response.end();

        return;
    }

    const file = fileFor(url.pathname);

    if (file !== null) {
        serveFile(request, response, file);

        return;
    }

    serveFile(request, response, path.join(root, '404.html'), 404);
});

server.listen(port, '127.0.0.1', () => {
    console.log(`Static GitChronicle on http://127.0.0.1:${port} (from ${output})`);
});
