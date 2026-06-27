# =============================================================================
# Dockerfile — PHP 7.4-CLI with curl-impersonate-chrome
#
# This Dockerfile shows exactly how to install curl-impersonate into a
# Linux/PHP container. The binary replaces the standard cURL client and
# mimics a real Chrome browser TLS handshake — defeating Cloudflare WAF
# bot detection that normally blocks automated PHP cURL requests.
#
# curl-impersonate project: https://github.com/lwthiker/curl-impersonate
# =============================================================================

FROM php:7.4-cli

# --- OS Dependencies ----------------------------------------------------------
RUN apt-get update && apt-get install -y --no-install-recommends \
    curl \
    ca-certificates \
    # Required shared libs for curl-impersonate runtime
    libnss3 \
    libnspr4 \
    && apt-get clean \
    && rm -rf /var/lib/apt/lists/*

# =============================================================================
# Install curl-impersonate-chrome
#
# WHAT  : A patched version of cURL compiled with BoringSSL + uTLS.
#         It replicates the TLS ClientHello fingerprint of Chrome 116.
#
# WHY   : Standard cURL produces a TLS fingerprint (JA3 hash) that
#         Cloudflare's bot detection immediately flags as non-browser.
#         The server returns HTTP 403 "Attention Required" before the
#         request reaches the origin — no amount of User-Agent spoofing
#         can fix this because the TLS handshake happens BEFORE HTTP headers.
#
# HOW   : curl-impersonate uses uTLS to forge the TLS handshake byte-for-
#         byte to match Chrome's fingerprint. Cloudflare's JA3 check sees
#         a legitimate Chrome client and allows the request through.
#
# BINARY: curl_chrome116 — mimics Chrome 116 TLS fingerprint
# =============================================================================
RUN set -eux; \
    CUI_VERSION="v0.6.1"; \
    CUI_ARCH="x86_64-linux-gnu"; \
    CUI_URL="https://github.com/lwthiker/curl-impersonate/releases/download/${CUI_VERSION}/curl-impersonate-${CUI_VERSION}.${CUI_ARCH}.tar.gz"; \
    \
    mkdir -p /tmp/curl-impersonate; \
    \
    echo "→ Downloading curl-impersonate ${CUI_VERSION}..."; \
    curl -fsSL -o /tmp/curl-impersonate/cui.tar.gz "${CUI_URL}"; \
    \
    echo "→ Extracting binaries..."; \
    tar -xzf /tmp/curl-impersonate/cui.tar.gz -C /tmp/curl-impersonate; \
    \
    echo "→ Installing binaries to /usr/local/bin/..."; \
    # Install curl_chrome* and curl-impersonate-chrome wrapper scripts
    find /tmp/curl-impersonate -type f \( -name "curl_*" -o -name "curl-impersonate-*" \) \
        -exec mv {} /usr/local/bin/ \; ; \
    \
    echo "→ Setting executable permissions..."; \
    chmod +x /usr/local/bin/curl_* /usr/local/bin/curl-impersonate-* 2>/dev/null || true; \
    \
    echo "→ Cleaning up..."; \
    rm -rf /tmp/curl-impersonate; \
    \
    echo "→ Verifying installation:"; \
    /usr/local/bin/curl_chrome116 --version

# --- PHP Extensions -----------------------------------------------------------
RUN docker-php-ext-install \
    pdo_mysql \
    mbstring

# --- Working Directory ---------------------------------------------------------
WORKDIR /app

# --- Copy demo script ----------------------------------------------------------
COPY scrape.php /app/scrape.php

# --- Default command: run the demo scraper ------------------------------------
CMD ["php", "/app/scrape.php"]
