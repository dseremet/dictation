# Deploying

Two pieces, deployed independently:

| Piece | Runs on | Ships as |
|---|---|---|
| Engine (speech to text, all the CPU) | Engine server, or the app server for small installs | `ghcr.io/dseremet/dictation-engine` image + `engine/docker-compose.yml` + `.env` |
| Laravel package + front end | The Laravel app server | Composer / npm packages inside the app |

They talk over HTTP: the app's queue worker uploads the audio to the engine and
waits for the transcript. Nothing else connects them, so the engine can move
between hosts by changing `DICTATION_ENGINE_URL`.

## Topologies

- **Separate engine server (recommended).** The engine gets every core
  (`ASR_CPU_THREADS=0`), PHP and MySQL never compete with it. Bind the engine
  to the server's private IP (`ENGINE_BIND`), firewall the port to the app
  server, add TLS if there is no private network between them.
- **Same host.** Keep `ENGINE_BIND=127.0.0.1` and leave two cores for the app
  (`ASR_CPU_THREADS` = cores − 2).
- **GPU host.** Build with `Dockerfile.cuda` (`ENGINE_DOCKERFILE`), set
  `ASR_DEVICE=cuda`, `ASR_COMPUTE_TYPE=float16`; one GPU handles many doctors.

Step-by-step runbook: [`production.md`](production.md).

## Privacy checklist

- Audio stays on your servers: browser → your Laravel → your engine.
- The engine keeps nothing on disk (tmpfs) and logs no text.
- Recordings are served only through the authenticated stream route with
  `Cache-Control: private, no-store`.
- Between servers: private network or TLS, plus the bearer token.
- The optional LLM clean-up sends transcript *text* to a third party; keep it
  off unless you have the agreements in place.
