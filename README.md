# NOVA for Magento Open Source

This module connects Magento Open Source to the NOVA posting-service for automated publishing of CMS pages and catalog categories.

Use an existing CMS page or catalog category as the design for a store view. You can map headings, links, descriptions, supported category attributes and SEO metadata. New CMS pages are disabled and new categories are inactive by default, so you can review them before publication.

## Installation

Requires Magento CMS and Catalog modules 104.x and PHP 8.3 or later within 8.x. Install with Composer through your usual deployment process. The installation guide also covers using a release ZIP.

[Installation and updates](INSTALL.md) · [GitHub releases](https://github.com/InSpace-GEO/nova-magento-module/releases)

## Getting started

After installation, open **NOVA** in your **Magento Admin** to connect the site to the NOVA posting-service. Choose an example, map the fields you want NOVA to fill, then save and sync the layout. Review the first delivery in Magento Open Source before enabling automatic publication.

[Field mapping and delivery reference](docs/usage.md) · [Local development site](docs/usage.md#local-development-site) · [Contributor guide](AGENTS.md)
