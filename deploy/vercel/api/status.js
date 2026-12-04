'use strict';

/*
 * GET /api/status?id=&token= on Vercel: the state of one request, for the static /request/ page (see lib/requests.js).
 */

const requests = require('../lib/requests.js');

module.exports = async function handler(request, response) {
    const query = Object.fromEntries(new URL(request.url, 'http://localhost').searchParams);

    requests.send(response, await requests.handleStatus(query, process.env, fetch));
};
