# 🔓 PHP curl-impersonate Demo

> **A practical demonstration of bypassing Cloudflare WAF using `curl-impersonate-chrome`.**  
> This technique was used in production to automate data collection from government agricultural systems protected by Cloudflare bot detection.

---

## 🤔 The Problem: Why Standard PHP cURL Gets Blocked

When you make a request with standard PHP `curl`, Cloudflare doesn't even need to analyze your `User-Agent` header. It blocks the request at the **TLS handshake level** — before HTTP headers are ever sent.

Here's why:

```
Standard PHP cURL request flow:
  Client                    Cloudflare
    │                           │
    │── TCP SYN ──────────────► │
    │◄─ TCP SYN-ACK ────────── │
    │── TLS ClientHello ──────► │  ← Cloudflare inspects JA3 fingerprint HERE
    │                           │    JA3 = hash of TLS parameters
    │                           │    PHP cURL JA3 = known bot signature
    │◄─ HTTP 403 "Attention ─── │  ← Blocked! Never reaches origin server.
    │   Required"               │
```

**JA3 fingerprinting** hashes the TLS parameters in the `ClientHello` message:
- TLS version
- Cipher suites offered
- Extensions list
- Elliptic curves
- Elliptic curve point formats

Standard `OpenSSL`-based cURL produces a JA3 that is instantly recognizable as a non-browser — and Cloudflare blocks it regardless of `User-Agent`, cookies, or any HTTP-level tricks.

---

## ✅ The Solution: Forge the Browser TLS Fingerprint

`curl-impersonate` is a patched build of `curl` that uses **BoringSSL + uTLS** to replicate the exact TLS `ClientHello` of a real Chrome browser.

```
curl-impersonate request flow:
  Client                    Cloudflare
    │                           │
    │── TCP SYN ──────────────► │
    │◄─ TCP SYN-ACK ────────── │
    │── TLS ClientHello ──────► │  ← JA3 fingerprint = Chrome 116 ✓
    │   (forged as Chrome 116)  │    Cloudflare sees legitimate browser
    │◄─ TLS ServerHello ─────── │  ← Handshake allowed
    │── HTTP GET /... ────────► │  ← Request forwarded to origin
    │◄─ HTTP 200 OK ─────────── │  ← Success!
```

Because the TLS fingerprint is **byte-for-byte identical to Chrome 116**, Cloudflare's bot detection cannot distinguish it from a real user.

---

## 📂 Files

```
php-curl-impersonate-demo/
├── Dockerfile    # Installs curl-impersonate-chrome into a PHP container
└── scrape.php    # PHP script that invokes the binary via shell_exec()
```

---

## 🚀 Quick Start

### Option 1 — Run with Docker (Recommended)

```bash
# Build the image (this installs curl-impersonate inside the container)
docker build -t php-curl-impersonate-demo .

# Run against a public test URL
docker run --rm php-curl-impersonate-demo php /app/scrape.php

# Run against a custom URL
docker run --rm php-curl-impersonate-demo \
  php /app/scrape.php --url="https://httpbin.org/headers"

# Enable debug output (shows response headers)
docker run --rm -e DEBUG=1 php-curl-impersonate-demo \
  php /app/scrape.php --url="https://httpbin.org/headers"
```

### Option 2 — Run Locally (Linux only)

```bash
# Install curl-impersonate manually
curl -fsSL https://github.com/lwthiker/curl-impersonate/releases/download/v0.6.1/curl-impersonate-v0.6.1.x86_64-linux-gnu.tar.gz \
  | tar -xz -C /usr/local/bin/

# Run the script
php scrape.php --url="https://your-target.com"
```

---

## 🔍 How the Code Works

`scrape.php` constructs a shell command to invoke `curl_chrome116`:

```php
$command = implode(' ', [
    '/usr/local/bin/curl_chrome116',  // Binary that mimics Chrome 116 TLS
    '--silent',
    '--include',          // Include response headers
    '--location',         // Follow redirects
    '--max-time 30',
    '--cookie-jar /tmp/session_cookies.txt',  // Session persistence
    '--write-out "\n##STATUS:%{http_code}##"',
    escapeshellarg($url),
]);

$output = shell_exec($command);
```

The key insight: `curl_chrome116` is just a shell script that calls the impersonate binary with preset Chrome 116 TLS parameters. You get all the functionality of `curl` with a browser-grade TLS fingerprint.

---

## 🛡️ Available Chrome Profiles

| Binary | Chrome Version | Use Case |
|---|---|---|
| `curl_chrome99` | Chrome 99 | Older sites |
| `curl_chrome104` | Chrome 104 | General purpose |
| `curl_chrome110` | Chrome 110 | General purpose |
| `curl_chrome116` | Chrome 116 | **Recommended (latest)** |
| `curl_chrome119` | Chrome 119 | Latest fingerprint |
| `curl_firefox110` | Firefox 110 | Firefox fingerprint |

---

## ⚠️ Ethical Usage

This demo is intended for:
- ✅ Accessing your **own** data from APIs that incorrectly block legitimate automation
- ✅ Accessing **publicly available** government/open data portals
- ✅ Research and educational purposes

This is **not intended** for:
- ❌ Circumventing access controls on private systems
- ❌ Violating websites' Terms of Service
- ❌ Any malicious or harmful scraping activity

---

## 🔗 References

- [curl-impersonate GitHub](https://github.com/lwthiker/curl-impersonate)
- [JA3 TLS Fingerprinting — Salesforce Engineering](https://engineering.salesforce.com/tls-fingerprinting-with-ja3-and-ja3s-247362855967/)
- [uTLS — Mimic TLS Library](https://github.com/refraction-networking/utls)

---

## 📄 License

MIT License

---

> **Context:** This technique was applied in a production enterprise system to automate retrieval of agricultural subsidy data from government portals (`everval.pertanian.go.id`) that are protected by Cloudflare WAF. Standard PHP cURL was returning HTTP 403 consistently; switching to `curl-impersonate-chrome` resolved the issue completely with zero changes to the server-side logic.
