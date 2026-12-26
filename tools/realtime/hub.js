import { WebSocketServer } from 'ws';
import { createHmac, timingSafeEqual } from 'node:crypto';
import { createServer } from 'node:net';
import { EventEmitter } from 'node:events';
import { pathToFileURL } from 'node:url';

export function verify(message, kind, key) {
    const fields = message.split(':');
    if (fields.length !== 5 || fields[0] !== kind ||
        !fields.slice(1,4).every(x => /^[1-9][0-9]{0,18}$/.test(x)) ||
        !/^[a-f0-9]{64}$/.test(fields[4])) return null;
    const ttl = Number(fields[3]) - Date.now()/1000;
    if (ttl <= 0 || ttl > (kind === 'sub' ? 45 : 5)) return null;
    const mac = createHmac('sha256', key).update(fields.slice(0,4).join(':')).digest();
    return timingSafeEqual(mac, Buffer.from(fields[4], 'hex')) ? fields : null;
}

export function attach(hub, notifications, key) {
    if (!key || key.length < 32) throw Error('Missing MOODON_WS_KEY');
    const rooms = new Map();
    hub.on('connection', socket => {
        let room, user;
        let alive = true;
        socket.on('pong', () => { alive = true; });
        const pulse = setInterval(() => {
            if (!alive) return socket.terminate();
            alive = false;
            if (socket.readyState === 1) socket.ping();
        }, 15000);
        let deadline = setTimeout(() => socket.terminate(), 5000);
        socket.on('error', () => socket.terminate());
        socket.on('message', (bytes, binary) => {
            const ticket = !binary && verify(bytes.toString(), 'sub', key);
            if (!ticket || (room && (ticket[1] !== room || ticket[2] !== user))) {
                return socket.close(1008);
            }
            clearTimeout(deadline);
            deadline = setTimeout(() => socket.close(1008), Number(ticket[3])*1000-Date.now());
            if (room) return;
            room = ticket[1];
            user = ticket[2];
            if (!rooms.has(room)) rooms.set(room, new Set());
            rooms.get(room).add(socket);
            socket.send('ready');
        });
        socket.on('close', () => {
            clearTimeout(deadline);
            clearInterval(pulse);
            const group = rooms.get(room);
            group?.delete(socket);
            if (!group?.size) rooms.delete(room);
        });
    });
    notifications.on('message', bytes => {
        const event = verify(bytes.toString(), 'wake', key);
        if (!event) return;
        for (const socket of rooms.get(event[1]) || []) {
            if (socket.readyState === 1 && socket.bufferedAmount < 4096) socket.send('changed');
        }
    });
}

if (process.argv[1] && import.meta.url === pathToFileURL(process.argv[1]).href) {
    const expectedOrigin = process.env.MOODON_WS_ORIGIN || 'https://dev.moodon.top';
    const hub = new WebSocketServer({
        host: '127.0.0.1', port: Number(process.env.MOODON_WS_PORT || 9171), path: '/realtime', maxPayload: 256,
        verifyClient: ({origin}) => origin === expectedOrigin
    });
    const notifications = new EventEmitter();
    attach(hub, notifications, process.env.MOODON_WS_KEY);
    // systemd hands us a socket restricted to the dev PHP pool.
    if (process.env.LISTEN_PID !== String(process.pid) || process.env.LISTEN_FDS !== '1') {
        throw Error('Expected one systemd socket');
    }
    createServer(stream => {
        let body = '';
        stream.setTimeout(1000, () => stream.destroy());
        stream.on('error', () => stream.destroy());
        stream.on('data', chunk => {
            body += chunk.toString('ascii');
            if (body.length > 256) stream.destroy();
        });
        stream.on('end', () => {
            if (body.length <= 256) {
                for (const line of body.trim().split('\n')) notifications.emit('message', line);
            }
        });
    }).listen({ fd: 3 });
}
