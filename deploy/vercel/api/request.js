'use strict';

/*
 * POST /api/request on Vercel: the request form of the static site (see lib/requests.js).
 * A Vercel Node function: (request, response) with Node's own objects, no framework.
 */

const requests = require('../lib/requests.js');

const published = requests.loadPublished(__dirname);

module.exports = async function handler(request, response) {
    const body = request.method === 'POST' ? await requests.readJson(request) : null;
    const answer = await requests.handleRequest(
        { method: request.method, headers: request.headers, body, ip: requests.clientIp(request.headers, request.socket && request.socket.remoteAddress) },
        process.env,
        fetch,
        new Date(),
        published,
    );

    requests.send(response, answer);
};
