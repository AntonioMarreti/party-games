// Exercise ws framing over an in-memory duplex pair without opening ports.
import WebSocket from 'ws';
import { duplexPair } from 'node:stream';
import { EventEmitter, once } from 'node:events';
import { createHmac, randomBytes } from 'node:crypto';
import assert from 'node:assert/strict';
import { attach } from './hub.js';

const key = randomBytes(32).toString('hex');
const hub = new EventEmitter(), udp = new EventEmitter();
attach(hub, udp, key);
const [a,b] = duplexPair();
const server = new WebSocket(null, undefined, {autoPong:true});
const client = new WebSocket(null, undefined, {autoPong:true});
client._isServer = false;
const options = {maxPayload:256,allowSynchronousEvents:true};
server.setSocket(a,Buffer.alloc(0),options);
client.setSocket(b,Buffer.alloc(0),options);
hub.emit('connection',server);
function sign(kind) {
    const body = kind + ':1:1:' + (Math.floor(Date.now()/1000)+4);
    return body + ':' + createHmac('sha256',key).update(body).digest('hex');
}
const ready = once(client,'message');
client.send(sign('sub'));
assert.equal((await ready)[0].toString(),'ready');
const changed = once(client,'message');
udp.emit('message',Buffer.from(sign('wake')));
assert.equal((await changed)[0].toString(),'changed');
const closed = once(client,'close');
client.send('invalid');
assert.equal((await closed)[0],1008);
console.log('OK: ws masked frames, subscription, notification, rejection');
