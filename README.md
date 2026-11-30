# NOVA Magento Open Source module

Open NOVA field mapping in the CMS admin to configure a layout using an existing example page.

See [installation and updates](INSTALL.md) for the stable Composer package.

## NOVA connection and delivery logs

Each posting-service origin and website UUID has its own saved layouts. Switching back restores that connectionÃ¢â‚¬â„¢s revisions. Rotating a token keeps the same layouts. On upgrade, existing layouts belong to the currently configured connection. Layouts created before a site first connects follow that first connection.

If posting-service rejects delivery discovery with HTTP 401 or 403, **NOVA connection** shows the rejection. Check the website token and its delivery-read permission, then choose **Save connection** to recheck access and resume a waiting notification from its saved cursor.

In **Webhook publication mode**, select **Allow deliveries to publish new pages and categories** to honor explicit publication requests. The posting user needs CMS page save permission. The default accepts draft deliveries only. Public writes require a unique store view and locale, an unused CMS identifier and a URL outside registered storefront routes. Demo URLs still produce disabled review pages.

Choose **Allow deliveries to publish and update NOVA pages and categories** to let subsequent versions update an enabled page. The module checks the original site, source, URL and store assignment. A draft-intent update preserves an enabled page's status. Unmapped metadata and markup are retained. Previously mapped headings, paragraphs, links and image descriptions can be updated when their saved locations and text still match. Changed targets require review. Pages created before source ownership was recorded also require review.

Open **NOVA connection** in the mapping editor to save the service origin, website UUID, access token and notification signing secret. Administrators can refresh released deliveries from posting-service. Run the existing `bin/inspect-deliveries.php` command from the CMS root with the service environment variables unset to use the saved connection and record verified snapshots or failed inspections in the local delivery log. Explicit environment credentials keep their previous standalone behavior.

With saved credentials, run the delivery inspector with `--plan` to resolve each configured snapshot against its exact synchronized revision. It reports native destination field names and creation omissions. Missing optional values preserve existing content.

On a new catalog category, an optional mapped text attribute inherits the example value when the delivery leaves it out. An explicit creation omission leaves it blank. After the first completed write, editors can change either field and retry the delivery. NOVA checks supplied values and individually identifiable description elements while retaining unrelated edits. If the original write recorded no individual value for a supplied element, NOVA checks the complete stored description on retry.

## Guided layout editor

Definition lists expose each term and description as a separate destination. Omitting one clears its text and keeps the term and description paired. Try **Begrippen bij het behangen** in the local storefront.

Select a storefront image or its **Image description** field to map NOVA alt text. The module writes the description on that CMS page and preserves the image source. Choosing **Leave image description empty on new pages** writes an empty alt attribute for decorative images. Try the **Een drukproef beoordelen** example in the local demo catalog.

Sync captures the example CMS pageÃ¢â‚¬â„¢s content, metadata and page design settings in the site's private revision storage. Editing or deleting the example later leaves that revision usable. Sync again to capture edits for future deliveries. Revisions created before this feature continue to use their live example.

CMS pages share field rules when their store assignment, NOVA content type, Magento page layout and custom layout settings match. Selecting another example of that design in step 2 asks for confirmation when you save. Syncing the revision keeps its posting-service template ID. Existing shared rules stay with the design of their saved example. Deliveries for an earlier revision still refer to its original example. Layouts saved before this change keep their example-specific history.

The editor follows the WordPress pluginÃ¢â‚¬â„¢s static-layout workflow. Choose the NOVA content type and native destination, choose an example, then configure its content rules. Select a field from the list or click a uniquely identified field on the page. The preview displays the existing page and outlines the selected field. Posting-service performs content adaptation.

Step 2 also includes disabled CMS pages. Their admin-only preview renders the saved heading and CMS content. Storefront widgets, remote images and theme styling are available on the live storefront. The saved design can be used for deliveries while the example stays disabled.

Configure multiple fields before choosing **Save layout**. One save commits the field purposes, custom-purpose guidance and SEO selections together as a local revision. **Keep existing content** removes a field binding. **Omit this field from new pages** records a separate omission for an optional destination. Under **SEO metadata**, select the destination for NOVA's SEO title or meta description. New layouts preselect recognized native SEO fields. Previously saved layouts retain their selections. After saving a scalar layout, choose **Sync as content type default** to register its V3 template with posting-service and select it for that content type. This action requires configuration privileges and a site token with template-write access. A conflicting default or remote edit requires review. The plugin retains a local field map for each confirmed remote revision. Sites using NOVA-managed content templates use a separate service contract.

Run `docker compose exec -T web php /extension/tests/layout-rules.php` to verify revision, field, content type and locale isolation.

For a store with custom category attributes, open **Catalog categories** and select a category. Optional, store-view text and textarea attributes with standard text storage appear under their native labels. Click unique visible text in the preview or select the attribute from the field list, then choose its purpose or omit it from new categories. The primary description and a separate attribute can receive top and bottom category content in the same layout. A delivery writes mapped custom text in the selected store view. Recreating an attribute requires reviewing its mapping. Try **Kleurcollectie → Kleuradvies** on the local storefront.

In **Content rules → SEO metadata**, choose an unused custom category attribute and select **SEO title** or **Meta description**, then choose **Add SEO mapping**. Save the layout to retain the selection and any field guidance. The local **Staaladvies delen** category renders its **Metabeschrijving** attribute as the Open Graph description used for sharing.

## Local development site

The local storefront includes five native catalog category fixtures. Bosmotieven and Presentatiemateriaal show product grids in a two-column layout. Etalagegids uses a one-column layout, a CMS block and a separate SEO title. In Layout setup, choose Catalog categories to search a store view and preview the category alongside its native description and SEO fields. Continue to content rules to map the category name, description, SEO title, and meta description. The example picker shows the storefront path beside each category name. In Content rules, the desktop and mobile previews mark mapped, omitted, and available elements. Click a shared link element again to switch between its label and URL. Kleurcollectie has a formatted description. Click its heading or paragraph to map that element, or select the link URL from Destination field. Individual elements can be omitted. If an existing layout maps the entire description, remove that rule before mapping its elements. Category layouts are saved locally per store view, parent category and category design. Choose Okergeel under Kleurcollectie to sync a layout for that URL prefix. Posting-service can then select it for new sibling URLs while retaining the content type default for other paths. Sync the saved layout as a content type default to receive deliveries for new sibling categories. Magento uses the selected parent, store URL suffix, layout, and shared CMS block. New categories stay outside navigation. Drafts are inactive. When the connection allows publication and the delivery requests it, Magento enables the category in the destination store view. A newer version can update the same NOVA category. Live changes require the publish and update permission. Magento applies mapped values in the destination store view and preserves unmapped fields, including editor-written SEO. The CMS pages destination still creates CMS pages for all NOVA content types, including Category.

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

For a nested CMS page, **Sync for /Ã¢â‚¬Â¦/** registers a template for the pageÃ¢â‚¬â„¢s parent path and the selected NOVA content type. The content-type default continues to handle other paths. The editor offers this action when the example identifies one active store view, the secure and ordinary base paths agree, and Magento can serve the native CMS route. Try **Een wandkleur kiezen** in the local installation. Its **Sync for /index.php/wandadvies/** action includes the storefrontÃ¢â‚¬â„¢s configured front controller. A conflicting assignment for the same prefix requires review.

The mapping editor identifies supported storefront elements by their role and position, such as **H2 heading 1** and **Link 2 URL**. The editor includes the example copy beside each label and highlights unique matches. SEO and ambiguous fields can be selected from the field list. Synchronizing sends the structural labels to posting-service and retains each confirmed revision for deliveries that already reference it.

A signed ready notification starts discovery and processing for CMS pages and catalog categories. Magento checks the original URL, service URL ID, language and native ownership for each URL family. A translation that arrives first waits until its original is delivered. For originals delivered before URL-family metadata was available, Magento can recover the URL from the saved delivery record or an acknowledged publication receipt.

For a CMS page assigned to multiple store views, step 2 lets you preview a storefront and choose **Use this layout only for the selected store view**. A scoped layout has its own revision history and syncs with that store assignment. Leave the option unchecked to use the shared layout. A store-specific path sync is available when posting-service can distinguish the storefront by its URL path.

To install the optional Dutch storefront fixture, run `docker compose exec --user application -T web php /extension/dev/regional-store.php` and `docker compose exec --user application -T web php bin/magento cache:clean config full_page`. The fixture enables native store-code parsing and keeps the existing views' link formats. Search for **Materialen voor wandbekleding** and select **NOVA Nederlands** to preview [the shared example](http://127.0.0.1:18753/index.php/nova_nl/collectieadvies/materialen).

A translated CMS page has its own native page ID and store assignment. A translated catalog category shares the original catalog ID and parent. Copy, SEO, URL key and visibility are specific to the destination store view. Magento reports conflicting editorial overrides and URL changes that would also move descendant URLs for review. Incoming media imports remain open.

After changing the module locally, run `docker compose exec -T web sh /extension/dev/sync-module.sh`. To test translated pages and categories, run `docker compose exec --user application -T web php /extension/tests/regional-pages.php`. The test creates a temporary Dutch store view, checks the public storefront responses and removes its fixtures. See the [WordPress parity scenarios](docs/wordpress-parity.md) for the broader acceptance criteria.

The read-only command `php bin/inspect-deliveries.php` inspects the first page of discovery results using NOVA_SERVICE_URL, NOVA_SITE_ID and NOVA_SITE_TOKEN. It checks the site's identity, discovery identity, strong ETag and attempt header for each fetched snapshot. It outputs delivery identifiers and the cursor. Run `docker compose exec -T web sh /extension/tests/inspect-deliveries.sh` for the local fixture and rejected credential checks.

Run `php tests/publication-policy.php` for the publication-status regression cases. An optional first argument accepts the pinned WordPress publication-policy PHP file for a differential check.

Run the inspector from the installed Magento root with the saved connection. Use `--plan` to see destinations in a delivery's frozen mapping. Use `--create-draft` with `NOVA_CREATE_DRAFT_DELIVERY` and `NOVA_POSTING_USER_ID` to create one disabled CMS page as a review copy. The destination URL and locale must identify one store view. The writer checks the admin user's page-save ACL, preserves unrelated markup and rejects occupied URLs. A retry returns the existing disabled page. An interrupted save with an unconfirmed page ID requires manual review. Run `docker compose exec -T web php /extension/tests/native-draft.php` to exercise the local storefront.

Use `--deliver-draft` with the same selected UUID and posting user to report intake and the verified native save to posting-service. The saved site token needs `deliveries:read` and `receipts:write`. If the acknowledgment is lost, rerun the command for that delivery. The plugin retains the event ID and payload for each stage and reports the URL as provisional. Test interrupted acknowledgments locally with `docker compose exec -T web php /extension/tests/draft-receipts.php`.

Use the ready notification URL from **NOVA connection** when registering the site in posting-service. Save the matching signing secret and a posting user with native editing permissions. The webhook starts discovery after acknowledging the signed notification. To resume after a process interruption or retry a temporary service failure without another webhook, run the pluginÃ¢â‚¬â„¢s `bin/inspect-deliveries.php --listen-ready` under a process supervisor from the CMS root. The listener checks local state while idle. For a pending notification, it starts a worker when the earliest delivery or discovery retry is due. An authenticated notification wakes discovery using the saved service origin, token and cursor. **202 Accepted** confirms receipt of the notification. Delivery receipts report the subsequent native write.


If a mapped destination disappears from the example, open **Missing destination fields** in Content rules. Move its saved purpose and guidance to an available compatible field, or remove the rule. **Save layout** creates a revision. Sync that revision when the remaining destinations are ready.

In Content rules, page titles and recognized SEO fields offer purposes specific to those destinations. Older saved purposes remain available on their existing fields. Select **Require a supplied value for this field** to require an optional mapped destination in the synchronized template. Requirements from the native field definition are locked.
