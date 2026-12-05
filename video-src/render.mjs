// Render vsl-motion.html to frames with headless Chrome (CDP), then mux with the voice-over via ffmpeg.
//   node render.mjs                      -> full render to ../assets/video/vsl.mp4 (local server must run on :4321)
//   node render.mjs --stills 1.2,7,15    -> only PNG stills at those times (for checking layout)
import { spawn, spawnSync } from "node:child_process";
import { mkdirSync, writeFileSync, rmSync, existsSync } from "node:fs";
import { tmpdir } from "node:os";
import { join, resolve, dirname } from "node:path";
import { fileURLToPath } from "node:url";

const HERE = dirname(fileURLToPath(import.meta.url));
const URL = "http://127.0.0.1:4321/video-src/vsl-motion.html?render";
const CHROME = process.env.CHROME || "C:/Program Files/Google/Chrome/Application/chrome.exe";
const FPS = 30;
const args = process.argv.slice(2);
const stillsArg = args.includes("--stills") ? args[args.indexOf("--stills") + 1] : null;
const OUT_DIR = process.env.OUT_DIR || join(tmpdir(), "vsl-frames");
const OUT_MP4 = resolve(HERE, "../assets/video/vsl.mp4");

rmSync(OUT_DIR, { recursive: true, force: true }); mkdirSync(OUT_DIR, { recursive: true });
const profile = join(tmpdir(), "vsl-chrome-" + Date.now());
const chrome = spawn(CHROME, ["--headless=new", "--remote-debugging-port=9334", "--no-first-run", "--hide-scrollbars",
  "--user-data-dir=" + profile, "--force-device-scale-factor=1", "--disable-checker-imaging", "--run-all-compositor-stages-before-draw", "about:blank"], { stdio: "ignore" });
const sleep = (ms) => new Promise((r) => setTimeout(r, ms));

let targets;
for (let i = 0; i < 60; i++) {
  try { targets = await (await fetch("http://127.0.0.1:9334/json/list")).json(); if (targets.some((t) => t.type === "page")) break; } catch {}
  await sleep(200);
}
const ws = new WebSocket(targets.find((t) => t.type === "page").webSocketDebuggerUrl);
await new Promise((r) => (ws.onopen = r));
let id = 0; const pending = new Map();
ws.onmessage = (m) => { const d = JSON.parse(m.data); if (d.id && pending.has(d.id)) { pending.get(d.id)(d); pending.delete(d.id); } };
const cmd = (method, params = {}) => new Promise((r) => { const i = ++id; pending.set(i, r); ws.send(JSON.stringify({ id: i, method, params })); });
const js = async (expression) => {
  const r = await cmd("Runtime.evaluate", { expression, awaitPromise: true, returnByValue: true });
  if (r.result?.exceptionDetails) throw new Error(r.result.exceptionDetails.exception?.description || "JS error");
  return r.result?.result?.value;
};

await cmd("Emulation.setDeviceMetricsOverride", { width: 1920, height: 1080, deviceScaleFactor: 1, mobile: false });
await cmd("Page.enable");
await cmd("Page.navigate", { url: URL });
for (let i = 0; i < 100 && !(await js("!!window.READY").catch(() => false)); i++) await sleep(200);
if (!(await js("!!window.READY"))) throw new Error("page not ready (fonts/images)");
const duration = await js("window.DURATION");

const frame = async (t, file, format = "jpeg") => {
  await js(`window.render(${t}); Promise.all([...document.images].map(i => i.decode().catch(() => {}))).then(() => new Promise(r => requestAnimationFrame(() => requestAnimationFrame(r))))`);
  const r = await cmd("Page.captureScreenshot", format === "png" ? { format: "png" } : { format: "jpeg", quality: 94 });
  writeFileSync(file, Buffer.from(r.result.data, "base64"));
};

if (stillsArg) {
  for (const t of stillsArg.split(",").map(Number)) { await frame(t, join(OUT_DIR, `still-${t.toFixed(2)}.png`), "png"); }
  console.log("stills in", OUT_DIR);
} else {
  const n = Math.round(duration * FPS);
  const t0 = Date.now();
  for (let f = 0; f < n; f++) {
    await frame(f / FPS, join(OUT_DIR, `f${String(f).padStart(5, "0")}.jpg`));
    if (f % 150 === 0) console.log(`frame ${f}/${n}  ${((Date.now() - t0) / 1000).toFixed(0)}s`);
  }
  mkdirSync(dirname(OUT_MP4), { recursive: true });
  const ff = spawnSync("ffmpeg", ["-y", "-hide_banner", "-loglevel", "error",
    "-framerate", String(FPS), "-i", join(OUT_DIR, "f%05d.jpg"),
    "-i", join(HERE, "vo.mp3"),
    "-filter_complex", "[1:a]adelay=0|0,apad[a]", "-map", "0:v", "-map", "[a]",
    "-c:v", "libx264", "-preset", "slow", "-crf", "21", "-pix_fmt", "yuv420p", "-profile:v", "high", "-tune", "animation",
    "-c:a", "aac", "-b:a", "160k", "-ar", "48000", "-t", String(duration), "-movflags", "+faststart", OUT_MP4], { stdio: "inherit" });
  if (ff.status !== 0) throw new Error("ffmpeg failed");
  console.log("video:", OUT_MP4);
}
ws.close(); chrome.kill();
await sleep(500);
try { rmSync(profile, { recursive: true, force: true }); } catch {}
process.exit(0);
