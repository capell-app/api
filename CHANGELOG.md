# Changelog

All notable changes to `capell-app/api` will be documented in this file.

## Unreleased

- A page set to **No index** in its search settings is left out of the copies for AI tools and of their list of pages. Set on one language of a page, it counts for that language. The setting that turns the copies on says so. It needs Core 1.0.101 or later.
- The list of pages for AI tools (`/api/capell/agent/v1/pages`) comes in parts of up to 500 pages. `meta.nextUrl` is the address of the next part, and `null` in the last one; `?limit=` asks for shorter parts. A tool that reads every page of a larger site follows `meta.nextUrl`.
- A part of a page (`pages/chunks`) starts at its own heading, also when an earlier sentence holds the same words.
- A page with a date to come has one webhook message waiting for that date, however often the page is saved.
- The pictures of the Next.js starter that the Marketplace listing names come with the package.
- The API leaves out a block that the site knows and cannot show, such as one whose extension is off. A block that only your own front end draws still comes through; see "Resource boundaries" in the headless guide. It needs Layout Builder 1.0.67 or later.
- The page output in parts (`pages/chunks`) holds the words that stand before the first heading of a page.
- A `>` in a class or in the description of a picture no longer puts the rest of that tag into the text, the summary and the headings of a page.
- The page output for AI tools holds the words and headings of a page made of blocks, as a visitor reads them. The text and the summary of such a page were empty.
- Agent delivery answers at the address of a page that stays out of lists, such as an unlisted event, and its index does not name it. The lists of `/api/v1` do not name it either, and `/api/v1/pages/resolve` answers for it.
- The API answers only while the extension is on. Its routes were also there when the package was downloaded and never installed, or had been turned off. On a site that saves its routes with `route:cache` this follows the extension's state at each request, so turning it on needs no new deployment. The `/api/v1` addresses are no longer lost when the routes were saved before the API was turned on.
- The `page.published` webhook is also sent once to each site when a widget that shows page text expires, starts, is switched on or off, or is deleted.
- Agent Delivery's discovery address answers `304` to a repeat request again. Its `ETag` included the time of the request, so it changed every second and tools downloaded the same answer each time.
- The API and Agent Delivery leave out a page's text while its container is hidden; a preview still shows it. Changing a layout's containers now sends the `page.published` webhook once to each site that uses the layout.
- Require `capell-app/admin` directly. API's settings screen uses it, and Layout Builder already installed it, so nothing new is installed.
- Agent Delivery, the plain-text copy of published pages that AI tools read, is now part of API and free. `capell-app/agent-delivery` is replaced by this package through Composer `replace`, and `capell:upgrade` turns API on, with Layout Builder if it is missing, for a site that had Agent Delivery turned on. The `/api/capell/agent/v1` addresses, `Capell\AgentDelivery` classes, contributor tags and `capell-agent-delivery` config file are unchanged. A site that only used API now answers these addresses too, for pages that are already public.
- Add the supported `/api/v1` content API, bounded cursor collections, scoped preview tokens, revalidation headers and signed queued webhooks.
- Ship a private TypeScript SDK and a local Next.js example.
- Deprecate the previous resolver aliases without removing their payload contract.

- Prepared package metadata and documentation for ongoing Capell 0.0.x package work.
