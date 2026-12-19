# Changelog

All notable changes to `capell-app/api` will be documented in this file.

## Unreleased

- Require `capell-app/admin` directly. API's settings screen uses it, and Layout Builder already installed it, so nothing new is installed.
- Agent Delivery, the plain-text copy of published pages that AI tools read, is now part of API and free. `capell-app/agent-delivery` is replaced by this package through Composer `replace`, and `capell:upgrade` turns API on, with Layout Builder if it is missing, for a site that had Agent Delivery turned on. The `/api/capell/agent/v1` addresses, `Capell\AgentDelivery` classes, contributor tags and `capell-agent-delivery` config file are unchanged. A site that only used API now answers these addresses too, for pages that are already public.
- Add the supported `/api/v1` content API, bounded cursor collections, scoped preview tokens, revalidation headers and signed queued webhooks.
- Ship a private TypeScript SDK and a local Next.js example.
- Deprecate the previous resolver aliases without removing their payload contract.

- Prepared package metadata and documentation for ongoing Capell 0.0.x package work.
