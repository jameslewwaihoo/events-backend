import test from "node:test";
import assert from "node:assert/strict";
import { once } from "node:events";
import { randomBytes } from "node:crypto";
import { spawn, execFileSync } from "node:child_process";
import { copyFileSync, mkdirSync, mkdtempSync, realpathSync, symlinkSync, writeFileSync, rmSync } from "node:fs";
import { tmpdir } from "node:os";
import { resolve } from "node:path";
import { createServer } from "node:net";
import WebSocket from "ws";
import { startGarden } from "./garden-live.mjs";
import { avatarOptions, avatarStyle } from "../web/src/pages/wishAvatarOptions.js";

// Exercise the real preview router without adding a test RSVP to the user's garden.
test("only an avatar RSVP gets a signed pass and its public link cannot control it", { timeout: 15000 }, async t => {
  const root = resolve(import.meta.dirname, "..");
  const temp = realpathSync(mkdtempSync(resolve(tmpdir(), "garden-rsvp-")));
  const key = randomBytes(32);
  const db = temp + "/backend/database/wish-garden-preview.sqlite";
  const router = temp + "/preview/wish-garden.php";
  t.after(() => rmSync(temp, { recursive: true, force: true }));
  for (const sub of ["preview", "backend/database", "backend/storage/app"]) mkdirSync(temp + "/" + sub, { recursive: true });
  for (const sub of ["bootstrap", "public", "vendor"]) symlinkSync(root + "/backend/" + sub, temp + "/backend/" + sub);
  copyFileSync(root + "/preview/wish-garden.php", router);
  writeFileSync(temp + "/backend/storage/app/garden-preview.key", key);
  writeFileSync(db, "");
  const env = { ...process.env, PATH: "/opt/homebrew/bin:" + process.env.PATH,
    APP_ENV: "testing", APP_KEY: "base64:" + randomBytes(32).toString("base64"),
    DB_CONNECTION: "sqlite", DB_DATABASE: db, DB_URL: "", DATABASE_URL: "", CACHE_DRIVER: "array",
    MAIL_MAILER: "array", SESSION_DRIVER: "array", APP_CONFIG_CACHE: temp + "/unused.php" };
  execFileSync("php", [root + "/backend/artisan", "migrate", "--quiet"], { env });
  execFileSync("php", [router], { env });

  const portFinder = createServer().listen(0, "127.0.0.1");
  await once(portFinder, "listening");
  const address = "127.0.0.1:" + portFinder.address().port;
  portFinder.close();
  const php = spawn("php", ["-S", address, "-t", temp + "/backend/public", router], { env });
  t.after(() => php.kill());
  await once(php.stderr, "data");
  const api = "http://" + address + "/api/public/events/wedding-preview";
  async function submit(fields) {
    const res = await fetch(api + "/household-rsvp", { method: "POST",
      headers: { "Content-Type": "application/json", Accept: "application/json" },
      body: JSON.stringify({ attendance_status: "declined", public_wish: "Always happy together!", ...fields }) });
    assert.ok(res.ok, "Local RSVP returned " + res.status);
    return res.json();
  }
  const text = await submit({ name: "Text" });
  assert.equal(text.garden_pass, undefined);
  const avatar = { hair: "quiff", hair_color: "espresso", outfit: "sky", skin: "golden" };
  const reply = await submit({ name: "Guest with avatar", avatar });
  assert.ok(reply.garden_pass);
  const book = await (await fetch(api + "/guestbook?view=avatars&comment=" + reply.public_wish_token)).json();
  assert.equal(book.featured.garden_pass, undefined);
  const server = startGarden(key, 0);
  await once(server, "listening");
  t.after(() => server.close());
  async function visit(pass) {
    const visitor = new WebSocket("ws://127.0.0.1:" + server.address().port + "/garden", { origin: "http://127.0.0.1:4178" });
    await once(visitor, "open");
    visitor.send(JSON.stringify({ type: "join", pass }));
    const welcome = JSON.parse((await once(visitor, "message"))[0].toString());
    visitor.close();
    return welcome.self;
  }
  assert.equal((await visit(reply.public_wish_token)).wish, null);
  const player = await visit(reply.garden_pass);
  assert.equal(player.wish.id, book.featured.id);
  assert.equal(player.name, "Guest with avatar");
  assert.deepEqual(player.avatar, avatar);
  for (const [style, choices] of Object.entries(avatarOptions)) {
    for (const [hair] of choices.hair) {
      const look = { ...avatar, hair };
      assert.equal(avatarStyle(look), style);
      const saved = await submit({ name: "Style " + hair, avatar: look });
      assert.deepEqual(saved.public_wish_avatar, look);
      assert.deepEqual((await visit(saved.garden_pass)).avatar, look);
    }
  }

  // Fill only the disposable test database, using copies of a saved avatar.
  execFileSync("php", ["-r", `
    $db = new PDO("sqlite:".$argv[1]);
    $db->beginTransaction();
    for ($i=0; $i<100; $i++) {
      $db->exec("INSERT INTO wedding_wishes (event_id, submission_id, name, message, avatar, created_at)
      SELECT event_id, lower(hex(randomblob(16))), name, message, avatar, created_at
      FROM wedding_wishes WHERE avatar IS NOT NULL LIMIT 1");
    }
    $db->commit();
  `, db], { env });
  const first = await (await fetch(api + "/guestbook?view=avatars")).json();
  assert.equal(first.messages.length, 100);
  assert.ok(first.messages.every(w => w.avatar));
  const next = await (await fetch(api + "/guestbook?view=avatars&before=" + first.before)).json();
  assert.ok(next.messages.length && next.messages.every(w => w.id < first.before));
  assert.equal((await (await fetch(api + "/guestbook")).json()).messages.length, 18);
});
