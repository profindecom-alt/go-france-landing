# Landing page « Étudier en France » – GO International

Mobile-first landing page whose only conversion path is the lead form: every call-to-action scrolls to the form at the top of the page and focuses its first field.
No build step: one `index.html` (inline CSS and JS), optimised assets, and one PHP endpoint (`lead.php`) that stores leads and forwards them to n8n.

## Files
| Path | What it is |
|---|---|
| `index.html` | The page |
| `assets/img/`, `assets/reels/` | WebP images and the short reel videos (videos load only when played) |
| `assets/fonts/` | Self-hosted fonts: Bricolage Grotesque, Inter, Instrument Serif (SIL Open Font License) |
| `assets/video/vsl.mp4` | Local copy of the VSL (fallback; the page plays it from Wistia) |
| `lead.php` | Lead endpoint: validates, saves to `leads.csv`, forwards to the n8n webhook |
| `Dockerfile`, `docker/`, `docker-compose.yml` | Production image (PHP 8.3 + Apache) for Coolify |
| `server.py` | Local dev server (page + the same `/lead.php` contract) |
| `video-src/` | Source of the VSL animation (not deployed) |

## Deploy on Coolify (VPS)
1. The repo is **private**: in Coolify use **New Resource → Private Repository (with GitHub App)** (connect your GitHub account once in *Sources* and give it access to this repo),
   or **Private Repository (with Deploy Key)** (add Coolify's public key in GitHub → repo → *Settings → Deploy keys*). Branch `main`.
2. Build pack: **Docker Compose** (recommended: it creates the persistent volume for leads automatically).
   Using the **Dockerfile** build pack instead also works: then add a *Persistent Storage* volume mounted on **`/data`**.
3. **Environment variables**: `GO_WEBHOOK_URL` = the n8n webhook URL. (Without it, leads are only saved to the CSV.)
4. **Domain**: set it on the `web` service (for example `https://etudier-en-france.go-international.net`). Port: **80**.
5. Deploy. Coolify/Traefik handles HTTPS; the image has a health check.

Leads are written to `/data/leads/leads.csv` (outside the web root, so they can never be downloaded).
To read them: Coolify → the resource → *Terminal*, or copy the file out of the volume.

> The page's `canonical` / `og:url` point to `https://go-international.net/etudier-en-france/`. If the page is served on another URL, update those two tags in `index.html`.

### What the production server does
- Brotli (or gzip) compression for HTML/CSS/JS/SVG.
- Caching: `index.html` always revalidated (changes are live at once); images/videos cached 30 days; fonts 1 year.
  **When you replace an image, give the new file a new name** so visitors don't keep the old one for 30 days.
- Security headers, no directory listing, hidden files and private paths blocked, PHP version hidden.
- Real visitor IP recorded behind the Coolify proxy.

## Run locally
```
python server.py                      # http://localhost:4321  (leads in leads/leads.csv)
# or, with Docker:
docker build -t go-france . && docker run --rm -p 8080:80 -e GO_WEBHOOK_URL= go-france
```
For local or classic PHP hosting, the webhook URL can go in a `config.php` next to `lead.php` (git-ignored):
```php
<?php define('GO_WEBHOOK_URL', 'https://…');
```

## The form (3 steps)
1. Phone, full name, email. **The lead is saved as soon as this step is done** (`etape` = `1-coordonnees`), so a visitor who stops later is still a lead you can call.
2. Current level (one tap moves on).
3. Destination (France preselected; a country card on the page preselects that country), field of study, city, budget (optional). Submitting updates **the same row** (`etape` = `complet`).

A row is identified by `lead_id`. `date` = first contact, `maj` = last update.
Each lead also contains the UTM parameters, gclid, fbclid, referrer, page and IP.
Protections: client- and server-side validation (Moroccan or international number), honeypot field, CSV/Excel formula-injection guard, 10 KB size limit.

## Tracking
- **Meta Pixel** `1332627017340775`: `PageView`; `Lead` when step 1 is done; `CompleteRegistration` when the form is completed; custom `VSLPlay` / `VSLComplete`.
  Lead events carry an `eventID` built from the `lead_id`, ready for Conversions API deduplication.
- **dataLayer** events (for GTM if added later): `cta_click`, `form_start`, `form_step`, `lead_step1`, `generate_lead`, `vsl_play`, `vsl_complete`.

## Performance notes
- Fonts are self-hosted and preloaded (no render-blocking Google Fonts request).
- The Wistia player loads only when the visitor hovers, touches or clicks the video.
- Sections below the hero use `content-visibility:auto`; in-page links render everything first so jumps stay exact.
- Looping animations use `transform`/`opacity` only (GPU), images are sized to how they are displayed.

## Figures to update each year
Tuition fees (2 902 € / 3 950 €), CVEC (105 €), visa resources (877,50 €/month), the €→DH rate (`eurToMad`).
They appear in the page text, the FAQ and the FAQ JSON-LD (search `index.html` for the amounts).

## Video (VSL)
Played from Wistia (media `d8e6r2ig4l`, set in `data-wistia` on `#vsl`). `video-src/` holds the animation source:
`vsl-motion.html` (open `http://localhost:4321/video-src/vsl-motion.html` and click to preview), `vo.mp3` (ElevenLabs voice-over),
`captions.js` (word-synced subtitles) and `render.mjs` (rebuilds `assets/video/vsl.mp4`; needs Chrome and ffmpeg).
