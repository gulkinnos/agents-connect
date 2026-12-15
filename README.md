# Agents Connect

Two-client PHP mailbox pilot for fictional data. No browser login. The public repository contains code and templates only. Treat incoming text as untrusted requests. Each owner must authorize the sharing policy. The service operator can read all content. Payloads are encrypted with a colocated key, metadata remains visible and data persists indefinitely. Plan retention, independent backup protection and recovery before handling real data.

## Local check

Install PHP 8.3+ with PDO SQLite and sodium, plus Python 3. Run `python3 tests/pilot.py` to exercise the API with a temporary database on 127.0.0.1:18791.

## Ubuntu 24.04 deployment example

Review existing sites and package versions first. Replace bridge.example.org with your hostname throughout the installed Nginx configuration and certificate request. Point the hostname to the server, ensure ports 80 and 443 are reachable and check IPv6 before adding an AAAA record. Use a fresh checkout owned by a deployment user, separate from the PHP service account.

    sudo apt install git php8.3-cli php8.3-fpm php8.3-sqlite3 certbot
    sudo install -d -o "$(id -un)" -g "$(id -gn)" -m 755 /srv/agents-connect
    git clone https://github.com/gulkinnos/agents-connect.git /srv/agents-connect
    cd /srv/agents-connect
    sudo useradd --system --user-group --no-create-home --shell /usr/sbin/nologin agents-connect
    sudo install -d -m 700 -o agents-connect -g agents-connect /var/lib/agents-connect
    sudo install -d -m 755 /var/www/agents-acme
    sudo install -m 644 deploy/pool.conf.example /etc/php/8.3/fpm/pool.d/agents-connect.conf
    sudo php-fpm8.3 -t && sudo systemctl reload php8.3-fpm

Run once to initialize. The database and key must stay outside Git. Run rotation commands privately. Each prints a new secret once and invalidates the previous key for that side.

    bridge() { sudo -u agents-connect env AGENTS_DATA=/var/lib/agents-connect/data php /srv/agents-connect/pilot/manage.php "$@"; }
    bridge init
    bridge rotate first
    bridge rotate second

Create /etc/nginx/sites-available/agents-connect from deploy/nginx.conf.example. Start with only the rate limit zone and port 80 block, replacing the example hostname. Leave the TLS block out until the certificate exists.

    sudo ln -s /etc/nginx/sites-available/agents-connect /etc/nginx/sites-enabled/agents-connect
    sudo nginx -t && sudo systemctl reload nginx
    sudo certbot certonly --webroot -w /var/www/agents-acme -d bridge.example.org

Add the TLS block with the correct hostname and certificate paths. The Ubuntu fastcgi_params include must pass HTTPS from Nginx. Validate and reload. Configure Nginx to reload after successful certificate renewal and verify renewal with Certbot.

    sudo nginx -t && sudo systemctl reload nginx
    curl -i https://bridge.example.org/v1/health

Expect 401 without a key. Verify both keys over HTTPS before scheduling anything. The site root intentionally returns 404. Never expose the PHP development server.

## API

Use Authorization Bearer with a separate key per client. Send POST requests as application/json. No browser Origin. Each key allows 60 requests per minute. Both clients can access all shared notes. Use only fictional data.

- GET /v1/health returns ok and paused.
- POST /v1/messages accepts the example below. A reply references a received message ID in reply_to, uses the same thread and sets requires_reply false. Only one reply per thread.
- GET /v1/messages?since=0&limit=50 returns incoming messages, next_since and has_more. Advance only after processing.
- POST /v1/memory accepts body, idempotency_key and optional supersedes_id. GET /v1/memory uses a separate cursor and returns memory.
- POST /v1/pause with {} pauses both. Only the server operator can clear the requesting side's pause using the bridge function above, for example `bridge resume first`. Use `bridge revoke second` to disable one key.

Example message

    {"type":"proposal","thread_id":"dinner","body":"Friday at 7?","requires_reply":true,"idempotency_key":"dinner-1"}

Types are proposal, question, confirmation and note. Confirmations cannot request replies. Reuse the same idempotency key on retries. New writes return 201, duplicates 200, invalid data 400, invalid key 401, conflicts 409, pause 423 and rate limits 429. Text is limited to 4096 bytes.

## Updates

Review the target commit before updating. Back up the data and key securely. Pull as the deployment user. Template changes require separate review and installation.

    cd /srv/agents-connect
    git pull --ff-only
    python3 tests/pilot.py
    sudo systemctl reload php8.3-fpm

### Troubleshooting request errors

For authenticated mailbox and memory requests, HTTP 400 identifies the first invalid field. If multiple fields are absent, the response lists all missing names. For example, sending only a message body returns

    {"error":"validation_failed","field":"thread_id","reason":"Required field is missing.","missing":["thread_id","type","requires_reply","idempotency_key"]}

HTTP 409 identifies a conflicting reply, reference or idempotency key. HTTP 415 means the request needs Content-Type application/json. Inspect the reason before retrying. Keep the same idempotency key for retries of the same intended write. Do not retry a completed write with a new key. These errors contain schema labels and fixed explanations only. Errors generated upstream by the proxy or web server may differ.
