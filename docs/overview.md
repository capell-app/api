# API

<!-- prettier-ignore-start -->

You can show your published Capell pages on a separate website or mobile app, such as one built with Next.js or Nuxt. Your editors keep working in Capell as they do now.

Your developer can ask for one page by its address, list pages by type, search page titles or fetch a directory of pages. Pages that are live today are the only ones returned, and their content is cleaned of anything unsafe on the way out. The access is read-only and adds no admin screen. Drafts stay private unless your developer uses a personal key made for previewing.

AI tools get their own plain-text copy of each published page, without menus or cookie banners. A page you keep out of search engines is left out here too. It does not block AI crawlers and cannot promise that a tool will use what it finds.

When an editor publishes, saves or deletes a page, or a page's dates pass, Capell can send your front end a signed message. Sending starts once your developer has added the front end's address and a secret, and the messages go out as background jobs, so a queue worker needs to be running. Each message names the site and page that changed.

## What it does

API gives external systems a public, read-only way to retrieve published Capell page data. It is intended for headless sites and other frontend consumers; it cannot create or edit content. Trusted server-side preview tokens can read sanitised draft content.

## Do I need to do anything?

Usually no. It works behind the scenes once installed and configured. A developer uses the versioned public endpoint when another frontend needs published pages or an approved layout graph.

## Where it shows up

It does not add a day-to-day screen. Its effect appears in connected frontend systems that read published content.

## Plain text for AI tools

Published pages are also offered to AI tools as plain text under `/api/capell/agent/v1`, through the `discovery`, `pages`, `pages/manifest` and `pages/chunks` addresses. They are off until you turn them on: open Extensions, find API and choose Manage, then Settings, and turn on **Let AI tools read published pages**. A developer can turn them on instead with `CAPELL_AGENT_DELIVERY_ENABLED=true`. While off, every one of these addresses answers 404 and none is listed anywhere. Sites that had Agent Delivery on before it became part of API keep them on after upgrading. A page set to **No index** in its search settings is left out. A developer can leave out a page that search engines may show: set its `agent_delivery.enabled` metadata to `false` or `agent_delivery.exclude` to `true`.

To stop these addresses answering the public, a developer can set `access_mode` to `authenticated` in `config/capell-agent-delivery.php` and name who may read them. See the [contract](agent-delivery-contract.md), the [extension examples](agent-delivery-extension-contracts.md) and the [package author guide](agent-delivery-package-authors.md).

The older `capell-app/agent-delivery` package is replaced by this one. Addresses, configuration and contributor contracts are unchanged, and `capell:upgrade` turns API on for a site that used it.

## Good to know

- This package provides supported public delivery and token-scoped preview; new consumers should use the canonical `/api/v1/pages/resolve` endpoint. `/api/capell/v1/pages/resolve` stays available as a page-only resolver.
- Returned HTML and layout data are sanitized, and drafts, authoring state, and private admin data are not part of the public response.
- Ask a developer to review middleware, throttling, and any signed site/language context before exposing a new integration.

---

For developers: see the [README](../README.md).

<!-- prettier-ignore-end -->
