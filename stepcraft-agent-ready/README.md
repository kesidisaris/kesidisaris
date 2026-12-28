# Stepcraft Agent Ready

WordPress plugin for stepcraft.gr.

## Install

1. WP Admin → Plugins → Add New → Upload Plugin → `stepcraft-agent-ready.zip` → Activate.
2. Add this at the **top** of `.htaccess` (Hostinger File Manager, `public_html`), so LiteSpeed does not answer Markdown requests with cached HTML:

```apache
<IfModule LiteSpeed>
RewriteEngine On
RewriteCond %{HTTP_ACCEPT} text/markdown
RewriteRule .* - [E=Cache-Control:no-cache]
</IfModule>
```

3. LiteSpeed Cache → Purge All, then Cloudflare → Caching → Purge Everything.

## Check

```bash
curl -s https://stepcraft.gr/robots.txt
curl -s -o /dev/null -w '%{http_code}\n' https://stepcraft.gr/no-such-page
curl -s https://stepcraft.gr/.well-known/mcp/server-card.json
curl -s -H 'Accept: text/markdown' https://stepcraft.gr/ | head
```

## Notes

- Content signals are `search=yes, ai-input=yes, ai-train=no` (`SCAR_SIGNAL`).
- Activation sets Rank Math → General Settings → Redirections → Fallback Behavior to "Default 404". Deactivating does not restore the old homepage redirect.
- The Markdown homepage is the content of `/llms.txt`.
- The MCP endpoint (`/wp-json/stepcraft/v1/mcp`) is public and read-only: product search and contact details.
- Contact details are hard-coded in `scar_call_tool()`.
