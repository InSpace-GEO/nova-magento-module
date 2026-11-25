# NOVA Magento Open Source module

Open Content → NOVA field mapping. Select an active CMS page and a native metadata or heading field to create a disabled review copy with a separate URL key.

## Guided layout editor

The editor follows the WordPress plugin’s static-layout workflow. Choose the NOVA content type and native destination, choose an example, then configure its content rules. Select a field from the list or click a uniquely identified field on the page. Original and Proposed compare test copy in the preview.

Save a field purpose and optional instructions on this site. Each changed rule creates a revision for the selected content type and native example. “Unmapped” removes the selected field’s rule. Saving a rule, creating a review draft, and publishing through the CMS are separate operations. Local rules are available when reopening the same design. Synchronizing revisions to posting-service is pending.

Run `docker compose exec -T web php /extension/tests/layout-rules.php` to verify revision, field, content type and locale isolation.

## Local development site

Docker Compose binds the site to loopback port 18753. The source tree is mounted read-only inside the web container. CMS files and content persist in Docker volumes. The admin is at http://127.0.0.1:18753/admin_nova.

On a fresh checkout and empty volumes, run these PowerShell commands. The account is editor. The generated local password is stored in the ignored .local directory.

```powershell
docker compose up -d
docker compose exec -T web git clone --depth 1 --branch 2.4.8-p5 https://github.com/magento/magento2.git /app
New-Item -ItemType Directory -Force .local | Out-Null
$env:NOVA_LOCAL_PASSWORD = [Guid]::NewGuid().ToString('N') + 'Az7!'
Set-Content .local/editor-password.txt $env:NOVA_LOCAL_PASSWORD
docker compose exec -T -e NOVA_LOCAL_PASSWORD web sh /extension/dev/install.sh
Remove-Item Env:NOVA_LOCAL_PASSWORD
```

Use `docker compose stop` and `docker compose start` for an existing installation. The installer provisions a fresh example site.

## Delivery compatibility

This development version supports manual native review and a same-origin preview. The preview selects a unique storefront heading. SEO and ambiguous fields use the field list. Run `docker compose exec -T web sh /extension/dev/sync-module.sh` after editing the module. Automatic delivery execution, pinned mapping synchronization, multilingual writes, rich or repeated content, media imports and durable receipt recovery still need implementation and integration tests. The exception scenarios in [WordPress parity](docs/wordpress-parity.md) are acceptance criteria.

The read-only command `php bin/inspect-deliveries.php` inspects the first page of discovery results using NOVA_SERVICE_URL, NOVA_SITE_ID and NOVA_SITE_TOKEN. It checks the site's identity, discovery identity, strong ETag and attempt header for each fetched snapshot. It outputs delivery identifiers and the cursor. Run `docker compose exec -T web sh /extension/tests/inspect-deliveries.sh` for the local fixture and rejected credential checks.

Run `php tests/publication-policy.php` for the publication-status regression cases. An optional first argument accepts the pinned WordPress publication-policy PHP file for a differential check.
