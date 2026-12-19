# API Docs

Supported v1 headless content delivery with a typed SDK and Next.js example.

Start at the [package README](../README.md) when deciding whether to install this package. Use the docs below for setup, extension, debugging, and verification details.

- [Headless setup and webhooks](headless.md)
- [v1 contract](v1-contract.md)
- [TypeScript SDK](../sdk/README.md)
- [Next.js example](../examples/nextjs/README.md)

## Guides

| Doc                                                                        | Use it for                                                                         |
| -------------------------------------------------------------------------- | ---------------------------------------------------------------------------------- |
| [Overview](overview.md)                                                    | Package boundary, runtime surfaces, install notes, and first troubleshooting path. |
| [OpenAPI contract](openapi.yaml)                                           | Machine-readable v1 public page resolver paths, parameters, headers, and schemas.  |
| [Agent Delivery contract](agent-delivery-contract.md)                      | The plain-text pages AI tools read: addresses, payloads, caching and access.       |
| [Agent Delivery for package authors](agent-delivery-package-authors.md)    | How packages add metadata, passages, references and related addresses.             |
| [Agent Delivery extension examples](agent-delivery-extension-contracts.md) | Worked examples of each contributor contract.                                      |
| [Page API](page-api.md)                                                    | HTTP/API contracts, payloads, and integration behaviour.                           |

## Read Next

| Related doc                                                     | Why                                                   |
| --------------------------------------------------------------- | ----------------------------------------------------- |
| [Repository package docs](../../../docs/README.md)              | Cross-package workflow index and install-order notes. |
| [Layout Builder](../../layout-builder/docs/overview.md)         | Neighboring package in the same Capell workflow.      |
| [Frontend Authoring](../../frontend-authoring/docs/overview.md) | Neighboring package in the same Capell workflow.      |
