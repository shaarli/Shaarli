# Reverse proxy

If Shaarli is hosted on a server behind a [reverse proxy](https://en.wikipedia.org/wiki/Reverse_proxy) (i.e. there is a proxy server between clients and the web server hosting Shaarli), configure it accordingly.

In this example:

- The Shaarli application server exposes port `10080` to the proxy (for example docker container started with `--publish 127.0.0.1:10080:80`).
- The Shaarli application server runs at `127.0.0.1` (container). Replace with the server's IP address if running on a different machine.
- Shaarli's Fully Qualified Domain Name (FQDN) is `shaarli.mydomain.org`.
- No HTTPS is setup on the application server, SSL termination is done at the reverse proxy.

## Configuring trusted proxies

Shaarli needs to know which reverse proxy it runs behind so that it can identify the real client IP address. This is required for login brute-force protection (IP bans) and for [fail2ban](Server-configuration.md#fail2ban) to work.

In your [Shaarli configuration](Shaarli-configuration.md) `data/config.json.php`, add the IP address of your proxy under `security.trusted_proxies`:

```json
"security": {
    "trusted_proxies": ["1.2.3.4"]
}
```

### Which IP address to use

`trusted_proxies` must contain the address Shaarli sees in `REMOTE_ADDR` for requests coming from your proxy, i.e. the *direct peer* of the connection, not necessarily the proxy's public IP:

- Proxy on the same machine as Shaarli: usually `127.0.0.1` or the proxy's LAN address.
- Shaarli in a Docker container with the proxy connecting through a published port (for example `--publish 127.0.0.1:10080:80`): requests arrive from the Docker bridge gateway (typically `172.17.0.1`), not from the machine's public IP.

If you are unsure which address to use, temporarily leave `trusted_proxies` empty and check `data/log.txt`: every request will appear to come from your proxy's address; use that value.

### How Shaarli resolves the client IP

When a request comes from an IP listed in `trusted_proxies`, Shaarli reads the `X-Forwarded-For` header and uses the **right-most entry that is not a trusted proxy** as the client IP.

This means your proxy **must append** the real client IP to any existing `X-Forwarded-For` value (or overwrite it). All three examples below do this correctly:

- Apache HTTPD's `mod_proxy` adds `X-Forwarded-For` by default and appends to any value sent by the client.
- HAProxy's `option forwardfor` appends the client IP to the existing header.
- Nginx's `$proxy_add_x_forwarded_for` appends `$remote_addr` to any existing value.

If your proxy instead passes a client-supplied `X-Forwarded-For` header through unchanged, an attacker can spoof arbitrary source IPs: they can bypass Shaarli's login IP bans and cause fail2ban to ban other hosts. Never configure a proxy to forward untrusted `X-Forwarded-For` values as-is.

### When the client IP cannot be resolved

If `trusted_proxies` is configured but no usable `X-Forwarded-For` value arrives (for example the proxy does not set the header), Shaarli cannot determine the client IP:

- Login IP bans are **disabled** for those requests.
- Log lines contain an empty IP field (`[date] [level] -  - message` instead of `[date] [level] - <ip> - message`), so the fail2ban filter documented in [Server configuration](Server-configuration.md#fail2ban) will not match them either.

If you see log lines without a usable IP, or bans that never trigger, verify that your proxy sends `X-Forwarded-For` and that its address is correctly listed in `trusted_proxies`.

See also [proxy-related](https://github.com/shaarli/Shaarli/issues?utf8=%E2%9C%93&q=label%3Aproxy+) issues.


## Apache

```apache
<VirtualHost *:80>
    ServerName shaarli.mydomain.org

    # For SSL/TLS certificates acquired with certbot or self-signed certificates
    # Redirect HTTP requests to HTTPS, except Let's Encrypt ACME challenge requests
    RewriteEngine on
    RewriteRule ^.well-known/acme-challenge/ - [L]
    RewriteCond %{HTTP_HOST} =shaarli.mydomain.org
    RewriteRule  ^ https://shaarli.mydomain.org%{REQUEST_URI} [END,NE,R=permanent]
</VirtualHost>

# SSL/TLS configuration for Let's Encrypt certificates managed with mod_md
#MDomain shaarli.mydomain.org
#MDCertificateAgreement accepted
#MDContactEmail admin@shaarli.mydomain.org
#MDPrivateKeys RSA 4096

<VirtualHost *:443>
    ServerName shaarli.mydomain.org

    # SSL/TLS configuration for Let's Encrypt certificates acquired with certbot standalone
    SSLEngine             on
    SSLCertificateFile    /etc/letsencrypt/live/shaarli.mydomain.org/fullchain.pem
    SSLCertificateKeyFile /etc/letsencrypt/live/shaarli.mydomain.org/privkey.pem
    # Let's Encrypt settings from https://github.com/certbot/certbot/blob/main/certbot/src/certbot/_internal/plugins/apache/tls_configs/current-options-ssl-apache.conf
    SSLProtocol             all -SSLv2 -SSLv3 -TLSv1 -TLSv1.1
    SSLCipherSuite          ECDHE-ECDSA-AES128-GCM-SHA256:ECDHE-RSA-AES128-GCM-SHA256:ECDHE-ECDSA-AES256-GCM-SHA384:ECDHE-RSA-AES256-GCM-SHA384:ECDHE-ECDSA-CHACHA20-POLY1305:ECDHE-RSA-CHACHA20-POLY1305:DHE-RSA-AES128-GCM-SHA256:DHE-RSA-AES256-GCM-SHA384
    SSLHonorCipherOrder     off
    SSLSessionTickets       off
    SSLOptions +StrictRequire

    # SSL/TLS configuration for self-signed certificates
    #SSLEngine             on
    #SSLCertificateFile    /etc/ssl/certs/ssl-cert-snakeoil.pem
    #SSLCertificateKeyFile /etc/ssl/private/ssl-cert-snakeoil.key

    # let the proxied shaarli server/container know HTTPS URLs should be served
    RequestHeader set X-Forwarded-Proto "https"

    # send the original SERVER_NAME to the proxied host
    ProxyPreserveHost On
    
    # pass requests to the proxied host
    # sets X-Forwarded-For, X-Forwarded-Host and X-Forwarded-Server headers
    ProxyPass        / http://127.0.0.1:10080/
    ProxyPassReverse / http://127.0.0.1:10080/
</VirtualHost>
```


## HAProxy


```
global
    [...]

defaults
    [...]

frontend http-in
    bind :80
    redirect scheme https code 301 if !{ ssl_fc }
    bind :443 ssl crt /path/to/cert.pem
    default_backend shaarli

backend shaarli
    mode http
    option http-server-close
    option forwardfor
    http-request set-header X-Forwarded-Proto https
    http-request set-header X-Forwarded-Host %[req.hdr(host)]
    http-request set-header X-Forwarded-Port 443
    server shaarli1 127.0.0.1:10080
```

N.b.: the `X-Forwarded-Port` header is optional. If your frontend listens on a non-standard port, use `%[dst_port]` instead of a fixed value.

- [HAProxy documentation](https://docs.haproxy.org/)

## Nginx


```nginx
http {
    [...]

    index index.html index.php;

    root        /home/john/web;
    access_log  /var/log/nginx/access.log combined;
    error_log   /var/log/nginx/error.log;

    server {
        listen       80;
        server_name  shaarli.mydomain.org;
        # redirect HTTP to HTTPS
        return       301 https://shaarli.mydomain.org$request_uri;
    }

    server {
        listen       443 ssl http2;
        server_name  shaarli.mydomain.org;

        ssl_certificate       /path/to/certificate
        ssl_certificate_key   /path/to/private/key

        # if shaarli is installed in a subdirectory of the main domain, edit the location accordingly
        location / {
            proxy_set_header  X-Real-IP         $remote_addr;
            proxy_set_header  X-Forwarded-For   $proxy_add_x_forwarded_for;
            proxy_set_header  X-Forwarded-Proto $scheme;
            proxy_set_header  X-Forwarded-Host  $host;

            # pass requests to the proxied host
            proxy_pass             http://localhost:10080/;
            proxy_set_header Host  $host;
            proxy_connect_timeout  30s;
            proxy_read_timeout     120s;
        }
    }
}
```

## References

- [`X-Forwarded-Proto`](https://developer.mozilla.org/en-US/docs/Web/HTTP/Headers/X-Forwarded-Proto)
- [`X-Forwarded-Host`](https://developer.mozilla.org/en-US/docs/Web/HTTP/Headers/X-Forwarded-Host)
- [`X-Forwarded-For`](https://developer.mozilla.org/en-US/docs/Web/HTTP/Headers/X-Forwarded-For)
