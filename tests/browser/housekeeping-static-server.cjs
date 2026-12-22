// Serves isolated SQLite-test HTML and public static assets only; never executes Laravel or accepts writes.
const http = require('node:http'), fs = require('node:fs'), path = require('node:path');
const fixtureRoot = path.resolve('storage/app/housekeeping-browser'), assetRoot = path.resolve('public');
http.createServer((req, res) => {
    if (req.method !== 'GET') { res.writeHead(405); return res.end('Read-only fixture'); }
    const url = new URL(req.url, 'http://127.0.0.1:9357');
    const fixture = url.pathname.match(/^\/(reports|dashboard|labels|mobile-room|hk-settings|pool-index|pool-settings|pool-create|pool-show|pool-reception|pool-receipt|pool-safety|pool-reports|photo-index|photo-calendar|photo-create|photo-show|photo-settings-category|photo-settings-venue|photo-settings-rate|photo-settings-exemption)\.html$/);
    const root = fixture ? fixtureRoot : assetRoot;
    const file = path.resolve(root, fixture ? fixture[1] + '.html' : '.' + decodeURIComponent(url.pathname));
    if (!file.startsWith(root + path.sep) || !fs.existsSync(file) || !fs.statSync(file).isFile() || /\.php$/i.test(file)) { res.writeHead(404); return res.end('Missing fixture asset'); }
    res.setHeader('Cache-Control', 'no-store'); res.setHeader('Content-Type', ({ '.html': 'text/html', '.css': 'text/css', '.js': 'text/javascript', '.svg': 'image/svg+xml', '.png': 'image/png', '.woff2': 'font/woff2' })[path.extname(file)] || 'application/octet-stream'); fs.createReadStream(file).pipe(res);
}).listen(9357, '127.0.0.1', () => process.stdout.write('Housekeeping read-only fixtures: http://127.0.0.1:9357\n'));
