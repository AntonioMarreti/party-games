import { attach, verify } from '../tools/realtime/hub.js';
import { EventEmitter } from 'node:events';
import { execFileSync } from 'node:child_process';
import { readFileSync } from 'node:fs';
import { runInNewContext } from 'node:vm';
import { setTimeout as wait } from 'node:timers/promises';
import assert from 'node:assert/strict';
import { randomBytes } from 'node:crypto';

const key = randomBytes(32).toString('hex');
const [first, second, other, wake] = execFileSync('php', ['-r', `
require 'server/lib/realtime.php';
putenv('MOODON_WS_KEY=' . $argv[1]);
$_SERVER['HTTP_HOST']='moodon.top';
if (moodRealtimeKey() !== '') exit(1);
putenv('MOODON_WS_HOST=moodon.top');
if (moodRealtimeKey() !== $argv[1]) exit(1);
$_SERVER['HTTP_HOST']='dev.moodon.top';
if (moodRealtimeKey() !== '') exit(1);
putenv('MOODON_WS_HOST');
$_SERVER['HTTP_HOST']='dev.moodon.top';
foreach ([['sub',1,1],['sub',1,2],['sub',2,3],['wake',1,2]] as $args)
    echo moodSign(...array_merge($args,[moodRealtimeKey()])), PHP_EOL;
`, key]).toString().trim().split('\n');
assert(!verify(first.replace('sub:1','sub:2'), 'sub', key));
assert(!verify(first, 'wake', key));
const hub = new EventEmitter(), udp = new EventEmitter();
attach(hub,udp,key);
class Peer extends EventEmitter {
    readyState = 1;
    bufferedAmount = 0;
    messages = [];
    send(data) { this.messages.push(data); }
    close() { this.emit('close'); this.readyState = 3; }
}
const peers = Array.from({length: 1000}, (_, i) => {
    const peer = new Peer();
    hub.emit('connection', peer);
    peer.emit('message',[first,second,other][i%3]);
    return peer;
});
udp.emit('message',Buffer.from(first));
udp.emit('message',Buffer.from(wake));
peers.forEach((peer,i) => {
    assert.deepEqual(peer.messages, i%3 === 2 ? ['ready'] : ['ready','changed']);
    peer.emit('message',i%3 === 2 ? first : other);
    assert.equal(peer.readyState,3);
});
let client, count = 0;
class Socket {
    constructor(url) { this.url = url; client = this; }
    readyState = 1;
    send(data) { assert.equal(data,first); }
    close() { this.onclose(); }
}
const roomRealtimeSource = readFileSync('js/modules/room-realtime.js','utf8');
const window = { WebSocket: Socket, checkState: async () => count++ };
runInNewContext(roomRealtimeSource, {
    window, WebSocket: Socket, location:{origin:'https://dev.moodon.top', host:'dev.moodon.top'},
    document:{hidden:false}, setTimeout, clearTimeout
});
const rt = window.RoomRealtime;
const snapshot = {ws_ticket:first, room:{status:'waiting'}};
rt.sync(snapshot);
assert.equal(client.url, 'wss://dev.moodon.top/realtime');
assert(!rt.skipPoll());
client.onopen();
client.onmessage({data:'ready'});
assert(rt.skipPoll());
for(let i=0;i<100;i++) client.onmessage({data:'changed'});
await wait(180);
assert.equal(count,1);
rt.sync({...snapshot,room:{status:'playing'}});
assert(!rt.skipPoll());
client.onmessage({data:'changed'});
rt.stop();
rt.sync(snapshot);
client.onmessage({data:'ready'});
await wait(180);
assert.equal(count,2);
client.close();
assert(!rt.skipPoll());

client = null;
const prodWindow = { WebSocket: Socket, checkState: async () => count++ };
runInNewContext(roomRealtimeSource, {
    window: prodWindow, WebSocket: Socket, location:{origin:'https://moodon.top', host:'moodon.top'},
    document:{hidden:false}, setTimeout, clearTimeout
});
prodWindow.RoomRealtime.sync(snapshot);
assert.equal(client?.url, 'wss://moodon.top/realtime');
client.onopen();
client.onmessage({data:'ready'});
assert(prodWindow.RoomRealtime.skipPoll());
prodWindow.RoomRealtime.stop();

client = null;
const otherWindow = { WebSocket: Socket, checkState: async () => count++ };
runInNewContext(roomRealtimeSource, {
    window: otherWindow, WebSocket: Socket, location:{origin:'https://example.com', host:'example.com'},
    document:{hidden:false}, setTimeout, clearTimeout
});
otherWindow.RoomRealtime.sync(snapshot);
assert.equal(client, null);
console.log('OK: PHP signatures, isolation, 1000 simulated peers, burst, resubscribe, fallback, dev/prod origins');
