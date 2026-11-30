# NOVA for Magento Open Source

This module connects Magento Open Source to the NOVA posting-service for automated publishing of CMS pages and catalog categories. Deliveries create disabled review copies by default.

## Installation

Requires Magento CMS and Catalog modules 104.x and PHP 8.3 or later within 8.x. Install with Composer through your usual deployment process. The installation guide also covers using a release ZIP.

[Installation and updates](INSTALL.md) · [GitHub releases](https://github.com/InSpace-GEO/nova-magento-module/releases)

## Connect your site

1. Open **NOVA connection** in the CMS admin. Enter the posting-service URL, website UUID, access token and signing secret. Choose a posting user with access to the destination.
2. Register the ready notification URL with the posting-service. A signed notification prompts the module to fetch waiting deliveries.
3. Open **Layout setup**. Select a store view and choose CMS pages or catalog categories. Map supported headings, links, descriptions, category attributes and SEO metadata. Click a field in the preview or select it from the field list. Assign a purpose, keep the example content or omit an optional field on creation.
4. Save and sync the layout. Send a draft delivery, review the result in Magento Open Source and check the delivery log under **NOVA connection**. Enable publication when the site is ready.

[Field mapping and delivery reference](docs/usage.md) · [Local development site](docs/usage.md#local-development-site) · [Contributor guide](AGENTS.md)
