import { createServer } from "node:http";
import { createHmac, randomBytes, timingSafeEqual } from "node:crypto";
import { readFileSync, writeFileSync } from "node:fs";
import { WebSocketServer, WebSocket } from "ws";
import { actions, greetings } from "../web/src/pages/gardenActions.js";
import { terracePoint } from "../web/src/pages/gardenMotion.js";
import { randomWishAvatar } from "../web/src/pages/wishAvatarOptions.js";

const production = process.env.NODE_ENV === "production";
const origin = production ? "https://whywedo.life" : "http://127.0.0.1:4178";

// Share a single status request across simultaneous arrivals.
let pending;
async function gardenEnabled() {
  if (!production) return true;
  pending ??= fetch("http://web:8081/api/public/events/james-and-poh-yee/garden-status", { signal: AbortSignal.timeout(3000) })
    .then(async response => response.ok && (await response.json()).avatars_enabled === true)
    .catch(() => false)
    .finally(() => { pending = null; });
  return pending;
}

function readPass(pass, key) {
  if (typeof pass !== "string") return;
  const [data, signature] = pass.split(".");
  if (!/^[a-f0-9]{64}$/.test(signature)) return;
  const expected = createHmac("sha256", key).update(data).digest();
  if (!timingSafeEqual(expected, Buffer.from(signature, "hex"))) return;
  const { expires, wish } = JSON.parse(Buffer.from(data, "base64").toString());
  if (expires > Date.now() / 1000) return wish;
}

// Positions and reactions are never written to disk.
export function startGarden(key, port = 4179) {
  const server = createServer((req, res) => {
    if (req.url === "/ready") res.end("garden-live");
    else res.writeHead(404).end();
  });
  const room = new WebSocketServer({
    server, path: "/garden", maxPayload: 16384,
    verifyClient: info => info.origin === origin && room.clients.size < 50,
  });
  const players = new Map();
  const positions = new Map();
  let sequence = 0;
  function broadcast(event, except) {
    const json = JSON.stringify(event);
    for (const client of players.keys()) {
      if (client === except || client.readyState !== WebSocket.OPEN) continue;
      if (client.bufferedAmount > 256000) client.terminate();
      else client.send(json);
    }
  }

  room.on("connection", socket => {
    let player, joining = false;
    const allowed = gardenEnabled();
    let lastMove = 0, lastAction = 0;
    socket.alive = true;
    const timeout = setTimeout(() => socket.close(1008), 5000);
    socket.on("pong", () => { socket.alive = true; });
    socket.on("error", () => socket.terminate());
    socket.on("close", () => {
      clearTimeout(timeout);
      if (!players.delete(socket)) return;
      const { wish, x, y, id } = player;
      if (wish) {
        positions.set(wish.id, { x, y });
        if (positions.size > 500) positions.delete(positions.keys().next().value);
      }
      broadcast({ type: "leave", id });
    });
    socket.on("message", async (raw, binary) => {
      if (binary) return socket.close(1003);
      let msg;
      try { msg = JSON.parse(raw.toString()); } catch { return socket.close(1007); }
      if (!msg || typeof msg !== "object") return;
      if (!player) {
        if (joining || msg.type !== "join") return socket.close(1008);
        joining = true;
        if (!await allowed) return socket.close(4003);
        if (socket.readyState !== WebSocket.OPEN) return;
        clearTimeout(timeout);
        const others = [...players.values()];
        const wish = readPass(msg.pass, key);
        const own = wish && !others.some(peer => peer.wish?.id === wish.id) ? wish : null;
        const id = ++sequence;
        const lanes = [800, 924, 676, 1048, 552];
        const occupied = [...others, ...positions.values()];
        const x = lanes.find(x => occupied.every(p => Math.abs(p.x - x) > 95 || p.y < 745)) ?? 800;
        const spot = own && positions.get(own.id);
        if (own) positions.delete(own.id);
        player = { id, x, y: 850, ...spot, wish: own, name: own?.name || "Guest " + id,
          avatar: own?.avatar ?? randomWishAvatar() };
        socket.send(JSON.stringify({ type: "welcome", self: player, others, positions: Object.fromEntries(positions) }));
        broadcast({ type: "arrive", player });
        players.set(socket, player);
        return;
      }
      const now = Date.now();
      if (msg.type === "move" && Number.isFinite(msg.x) && Number.isFinite(msg.y)) {
        if (now - lastMove < 55) return;
        lastMove = now;
        const point = terracePoint(msg.x, msg.y);
        Object.assign(player, point);
        broadcast({ type: "move", id: player.id, ...point }, socket);
      } else if (msg.type === "react" && now - lastAction >= 900) {
        if (typeof msg.action !== "string" ||
            !(Object.hasOwn(actions, msg.action) || Object.hasOwn(greetings, msg.action))) return;
        const target = msg.to == null ? null : [...players.values()].find(peer => peer.id === msg.to);
        if (msg.to != null && (!target || player === target)) return;
        lastAction = now;
        broadcast({ type: "react", id: player.id, action: msg.action, to: target?.id ?? null, at: now });
      }
    });
  });
  const timer = setInterval(async () => {
    if (room.clients.size && !await gardenEnabled()) {
      for (const client of room.clients) client.close(4003);
      positions.clear();
      return;
    }
    for (const client of room.clients) {
      if (!client.alive) client.terminate();
      else { client.alive = false; client.ping(); }
    }
  }, 15000);
  server.on("close", () => { clearInterval(timer); room.close(); });
  return server.listen(port, production ? "0.0.0.0" : "127.0.0.1");
}

if (import.meta.main && production) {
  if (!process.env.GARDEN_KEY) throw new Error("Missing garden key");
  startGarden(process.env.GARDEN_KEY);
} else if (import.meta.main) {
  const file = new URL("../backend/storage/app/garden-preview.key", import.meta.url);
  try { writeFileSync(file, randomBytes(32), { flag: "wx", mode: 0o600 }); }
  catch (error) { if (error.code !== "EEXIST") throw error; }
  startGarden(readFileSync(file)).on("listening", () => console.log("Local garden ready on 127.0.0.1:4179"));
}
