import http from 'node:http';
import { readFile } from 'node:fs/promises';
import { fileURLToPath } from 'node:url';
import path from 'node:path';

const root = path.dirname(fileURLToPath(import.meta.url));
const port = Number(process.env.PORT || 8081);
const files = new Map([
    ['/', ['resources/views/workspace.blade.php', 'text/html; charset=utf-8']],
    ['/style.css', ['public/style.css', 'text/css; charset=utf-8']],
    ['/workspace.js', ['public/workspace.js', 'text/javascript; charset=utf-8']],
    ['/workspace.css', ['public/workspace.css', 'text/css; charset=utf-8']]
]);

http.createServer(async (request, response) => {
    const entry = files.get(new URL(request.url, 'http://localhost').pathname);
    if (!entry) { response.writeHead(404); response.end('Not found'); return; }
    try {
        const body = await readFile(path.join(root, entry[0]));
        response.writeHead(200, { 'Content-Type': entry[1], 'Cache-Control': 'no-store' });
        response.end(body);
    } catch {
        response.writeHead(500); response.end('Unable to load preview.');
    }
}).listen(port, '127.0.0.1', () => console.log(`Template preview: http://127.0.0.1:${port}`));