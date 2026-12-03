---
paths:
  - 'Dockerfile'
  - 'docker/**'
---

# Docker / Coolify

## Separate Coolify services
Production has NO Redis: queue, cache and sessions all use the database (`QUEUE_CONNECTION=database`, `CACHE_STORE=database`, `SESSION_DRIVER=database`). Never hardcode a queue connection in `docker/supervisord.conf`: the Supervisord worker runs `queue:work --queue=scout,default,emails` so it follows `QUEUE_CONNECTION` (a hardcoded `redis` worker once left every email stuck in the `jobs` table with "Connection refused"). Meilisearch and the database run as separate Coolify containers; do not add `docker-compose.yml` (or similar) that bundles them into the app stack. The entrypoint only waits for Redis when `QUEUE_CONNECTION`, `CACHE_STORE` or `SESSION_DRIVER` is `redis`. Keep `DB_QUEUE_RETRY_AFTER` above the worker `--timeout` (300s).

## FCM service worker config from storage
Firebase SW loads `/firebase-messaging-config.js`, which Laravel renders from `storage/app/firebase-web-config.json` (`FirebaseWebConfig` + `firebase:sync-web-config`). Entrypoint runs that sync from `VITE_FIREBASE_*`. Nginx static `.js` location must `try_files $uri /index.php?$query_string` or Coolify returns 404 before PHP.
