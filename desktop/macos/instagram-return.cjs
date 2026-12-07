'use strict';

const { readFileSync } = require('node:fs');
const http = require('node:http');
const https = require('node:https');

const [certificate, privateKey] = process.argv.slice(2);
const callbackHost = '127.0.0.1:8947';
const origin = 'https://' + callbackHost;
const callbackPath = '/accounts/instagram/callback';
const headers = {
    'Cache-Control': 'no-store',
    'Referrer-Policy': 'no-referrer',
    'X-Content-Type-Options': 'nosniff',
    'Content-Security-Policy': "default-src 'none'; style-src 'unsafe-inline'; base-uri 'none'; frame-ancestors 'none'",
};

function say(response, status, message) {
    response.writeHead(status, { ...headers, 'Content-Type': 'text/plain; charset=utf-8' });
    response.end(message);
}

const server = https.createServer({
    cert: readFileSync(certificate),
    key: readFileSync(privateKey),
    requestTimeout: 10_000,
    headersTimeout: 5_000,
}, (request, response) => {
    if (request.method !== 'GET' || request.headers.host !== callbackHost) {
        return say(response, 404, 'This address is reserved for Goodform’s Instagram sign-in.');
    }

    if (request.url.length > 12_000) {
        return say(response, 400, 'This Instagram sign-in response is invalid.');
    }

    if (request.url === '/health') {
        return say(response, 200, 'Goodform’s secure Instagram return address is reachable on this Mac.');
    }

    if (request.url !== callbackPath && !request.url.startsWith(callbackPath + '?')) {
        return say(response, 404, 'This address is reserved for Goodform’s Instagram sign-in.');
    }

    const address = new URL(request.url, origin);
    const parameters = new URLSearchParams();
    for (const key of ['state', 'code', 'error', 'error_reason']) {
        const values = address.searchParams.getAll(key);
        if (values.length > 1 || values.some(value => value.length > 4096)) {
            return say(response, 400, 'This Instagram sign-in response is invalid.');
        }
        if (values.length === 1) {
            parameters.set(key, values[0]);
        }
    }

    if (!/^[A-Za-z0-9]{48}$/.test(parameters.get('state') ?? '')) {
        return say(response, 400, 'Start the Instagram sign-in from Channels in Goodform.');
    }

    const upstream = http.get({
        host: '127.0.0.1',
        port: 8946,
        path: callbackPath + '?' + parameters.toString(),
        timeout: 5000,
    }, incoming => {
        if (incoming.statusCode !== 200) {
            console.error(`Goodform Instagram return upstream status ${incoming.statusCode}`);
            incoming.resume();
            return say(response, 410, 'Open Goodform and start a new Instagram sign-in.');
        }

        response.writeHead(200, { ...headers, 'Content-Type': 'text/html; charset=utf-8' });
        incoming.pipe(response);
    });

    upstream.on('timeout', () => upstream.destroy(new Error('timeout')));
    upstream.on('error', error => {
        console.error('Goodform Instagram return upstream error:', error?.code || error?.message || 'unknown');
        if (!response.headersSent) {
            say(response, 503, 'Open Goodform and try connecting Instagram again.');
        } else {
            response.destroy();
        }
    });
});

server.listen(8947, '127.0.0.1');
