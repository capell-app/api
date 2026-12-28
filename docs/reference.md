# API reference

<!-- prettier-ignore-start -->

Developer reference for `capell-app/api`. Start with the [README](../README.md) for what the extension does and how to install it.

## Package Details

API is an **Available** Capell package in the **Capell Publishing** product group. It ships as `capell-app/api` and extends these surfaces: frontend.

- Status: Available
- Tier: free
- Bundle: publishing
- Composer package: `capell-app/api`
- Namespace: `Capell\Api`
- Theme key: not applicable

## Technical Shape

### Service providers

- `Capell\Api\Providers\ApiServiceProvider`
- `RegistersAgentDelivery`

### Config files

- `packages/api/config/capell-agent-delivery.php`
- `packages/api/config/capell-api.php`

### Settings migrations

- `packages/api/database/settings/2026_12_17_000001_create_api_settings.php`

### Settings classes

- `ApiSettings`

### Filament classes

- `ApiSettingsSchema`

### Route files

- `packages/api/routes/agent-delivery.php`
- `packages/api/routes/api.php`

### Listeners

- `QueueLayoutRevalidation`
- `QueuePageRevalidation`

### Actions

- `BuildPublicLayoutPayloadAction`
- `BuildPublicPagePayloadAction`
- `ResolveApiRequestContextAction`
- `BuildPageDataAction`
- `ListPagesAction`
- `ProjectPageResourcesAction`
- `QueueRevalidationWebhooksAction`
- `ResolvePageSourceAction`
- `ResolvePreviewAccessAction`
- `ValidatePublicLayoutPayloadBoundsAction`

### Data objects

- `LegacyPageResponseData`
- `PublicPagePayloadOptionsData`
- `ResolveApiRequestContextData`
- `ErrorData`
- `ListMetaData`
- `MediaData`
- `NavigationLinkData`
- `PageData`
- `PageListData`
- `PageResponseData`
- `PreviewAccessData`
- `ResourceListData`
- `RevalidationWebhookData`

### Jobs

- `DeliverRevalidationWebhookJob`

### Manifest contributions

- `agent-capability: Capell\AgentDelivery\Manifest\AgentDeliveryContractsContribution`
- `health-check: Capell\AgentDelivery\Health\AgentDeliveryHealthCheck`
- `health-check: Capell\Api\Health\ApiHealthCheck`
- `route: Capell\AgentDelivery\Manifest\AgentDeliveryRoutesContribution`
- `route: Capell\Api\Manifest\ApiRoutesContribution`
- `setting: Capell\Api\Manifest\ApiSettingsContribution`

### Health checks

- `Capell\AgentDelivery\Health\AgentDeliveryHealthCheck`
- `Capell\Api\Health\ApiHealthCheck`

### Cache tags

- `api`
- `agent-delivery`


## Data Model

This package has no schema impact. It extends Capell through `agent-capability` contributions, `health-check` contributions, `route` contributions, and `setting` contributions instead of declaring package-owned tables.

<!-- prettier-ignore-end -->
