import test from "node:test";
import assert from "node:assert/strict";
import { once } from "node:events";
import { createHmac, randomBytes } from "node:crypto";
import WebSocket from "ws";
import { startGarden } from "./garden-live.mjs";

const message = async client => JSON.parse((await once(client, "message"))[0].toString());
const send = (client, data) => client.send(JSON.stringify(data));

test("private preview passes, guests, movement, reactions, and disconnects", { timeout: 6000 }, async t => {
  const key = randomBytes(32);
  const server = startGarden(key, 0);
  await once(server, "listening");
  const clients = [];
  t.after(() => {
    clients.forEach(client => client.terminate());
    server.close();
  });
  const url = "ws://127.0.0.1:" + server.address().port + "/garden";
  async function join(pass) {
    const client = new WebSocket(url, { origin: "http://127.0.0.1:4178" });
    clients.push(client);
    await once(client, "open");
    send(client, { type: "join", pass });
    return [client, await message(client)];
  }
  const wish = { id: 42, name: "Local fixture", message: "Hello", avatar: { hair: "bob" } };
  const payload = Buffer.from(JSON.stringify({ wish, expires: Date.now() / 1000 + 120 })).toString("base64");
  const pass = payload + "." + createHmac("sha256", key).update(payload).digest("hex");
  const [a, first] = await join(pass);
  assert.deepEqual(first.self.wish, wish);
  const arrived = message(a);
  const [b, second] = await join(pass);
  assert.equal(second.self.wish, null);
  assert.equal(second.others[0].wish.id, 42);
  assert.ok(!JSON.stringify(second).includes(pass));
  assert.equal((await arrived).player.id, second.self.id);
  send(a, { type: "move", x: -8000, y: 399 });
  assert.deepEqual(await message(b), { type: "move", id: first.self.id, x: 72, y: 399 });
  send(a, { type: "react", action: "not-a-preset" });
  send(a, { type: "react", action: "dance", to: second.self.id });
  const [outgoing, incoming] = await Promise.all([message(a), message(b)]);
  assert.deepEqual(outgoing, incoming);
  assert.equal(outgoing.action, "dance");
  assert.equal(incoming.to, second.self.id);
  a.close();
  assert.deepEqual(await message(b), { type: "leave", id: first.self.id });
  const [, third] = await join(pass + "1");
  assert.equal(third.self.wish, null);
  assert.deepEqual(third.positions[wish.id], { x: 72, y: 399 });
  const [, fourth] = await join(pass);
  assert.deepEqual(fourth.self.wish, wish);
  assert.deepEqual([fourth.self.x, fourth.self.y], [72, 399]);
  assert.equal(fourth.positions[wish.id], undefined);
});
