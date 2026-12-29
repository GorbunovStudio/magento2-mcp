# Extending Magebit_Mcp — Adding a tool from another module

Third-party modules expose new MCP tools by implementing `Magebit\Mcp\Api\ToolInterface` and registering the class with the `ToolRegistry` via `etc/di.xml`. The registry is a DI-array — Magento merges contributions at compile time, so conflicts fail at `bin/magento setup:di:compile` rather than at runtime.

For a canonical satellite that ships a full catalog of read + write tools with caller-driven field selection, see `Magebit_McpOrderTools`. It demonstrates:

- The **field-resolver pattern** (`FieldResolverInterface` + `ResolverPipeline` in this module; per-entity sub-interfaces like `OrderFieldResolverInterface` in the satellite) for building tool responses out of DI-injected, 3rd-party-extendable fragments.
- The **underlying-ACL layering** (`UnderlyingAclAwareInterface`) for write tools that should refuse calls from admins who wouldn't have the equivalent permission in the admin UI. `tools/list` filters on it too, so such a tool is never advertised to a role that cannot call it.
- The **availability hook** (`AvailabilityAwareInterface`) for tools that need an optional module: while it is off the tool answers like an unregistered one.
- The **contextual-ACL layering** (`ContextualAclAwareInterface`, described below) for tools whose required permission is not knowable until the arguments arrive.

## Step 1 — Implement `ToolInterface`

```php
<?php
declare(strict_types=1);

namespace Vendor\Module\Mcp\Tool;

use Magebit\Mcp\Api\Data\ToolResultInterface;
use Magebit\Mcp\Api\ToolInterface;
use Magebit\Mcp\Model\Tool\Schema\Builder\StringBuilder;
use Magebit\Mcp\Model\Tool\Schema\Schema;
use Magebit\Mcp\Model\Tool\ToolResult;
use Magebit\Mcp\Model\Tool\WriteMode;
use Magento\Catalog\Api\ProductRepositoryInterface;

class ProductGet implements ToolInterface
{
    public const ACL_RESOURCE = 'Vendor_Module::mcp_tool_catalog_product_get';

    public function __construct(
        private readonly ProductRepositoryInterface $productRepository
    ) {
    }

    public function getName(): string
    {
        return 'catalog.product.get';
    }

    public function getTitle(): string
    {
        return 'Get Product';
    }

    public function getDescription(): string
    {
        return 'Return a product by SKU: name, price, status, visibility, stock.';
    }

    public function getInputSchema(): array
    {
        return Schema::object()
            ->string('sku', fn (StringBuilder $s) => $s
                ->minLength(1)
                ->maxLength(64)
                ->description('Product SKU.')
                ->required()
            )
            ->toArray();
    }

    public function getAclResource(): string
    {
        return self::ACL_RESOURCE;
    }

    public function getWriteMode(): WriteMode
    {
        return WriteMode::READ;
    }

    public function getConfirmationRequired(): bool
    {
        return false;
    }

    public function execute(array $args): ToolResultInterface
    {
        $product = $this->productRepository->get((string) $args['sku']);
        $payload = [
            'sku' => $product->getSku(),
            'name' => $product->getName(),
            'price' => (float) $product->getPrice(),
            'status' => (int) $product->getStatus(),
        ];

        return ToolResult::text(json_encode($payload, JSON_PRETTY_PRINT) ?: '{}', [
            'sku' => $product->getSku(),
        ]);
    }
}
```

## Declaring input schema

Use `Magebit\Mcp\Model\Tool\Schema\Schema` — a fluent, typed builder — rather than hand-writing JSON-Schema arrays. The builder locks in the invariants every MCP tool must honour (draft-07 `$schema`, `type=object`, `additionalProperties=false`) and refuses the composition keywords the spec forbids (`oneOf` / `anyOf` / `allOf` / `if` / `then` / `else` / `not` / `$ref` / `$defs`).

### Typed property builders

Type-hint the closure parameter (`fn (StringBuilder $s) => …`) — PHPStan level 9 in this module requires it, and it unlocks IDE autocomplete for the type-specific constraint methods inside the closure.

```php
use Magebit\Mcp\Model\Tool\Schema\Builder\{ArrayBuilder, BooleanBuilder, IntegerBuilder, NumberBuilder, ObjectBuilder, StringBuilder};

Schema::object()
    ->string('name', fn (StringBuilder $s) => $s
        ->minLength(1)->maxLength(255)->description('Display name.')->required()
    )
    ->integer('website_id', fn (IntegerBuilder $i) => $i->minimum(1)->description('Website scope.'))
    ->number('price', fn (NumberBuilder $n) => $n->minimum(0)->description('Gross price.'))
    ->boolean('is_active', fn (BooleanBuilder $b) => $b->description('Whether the entity is live.'))
    ->array('sku', fn (ArrayBuilder $a) => $a
        ->ofStrings(fn (StringBuilder $s) => $s->minLength(1))
        ->minItems(1)
        ->description('One or more SKUs.')
    )
    ->array('items', fn (ArrayBuilder $a) => $a->ofObjects(fn (ObjectBuilder $o) => $o
        ->string('item_id', fn (StringBuilder $s) => $s->minLength(1)->required())
        ->integer('qty', fn (IntegerBuilder $i) => $i->minimum(1)->required())
    ))
    ->object('comment', fn (ObjectBuilder $o) => $o
        ->string('text', fn (StringBuilder $s) => $s->minLength(1)->required())
        ->boolean('is_visible_on_front', fn (BooleanBuilder $b) => $b)
        ->description('Optional comment payload.')
    )
    ->toArray();
```

`->required()` on a property marks it required on the enclosing object — no separate `required` array to keep in sync. `->description()` is available at every level and belongs on every property: descriptions are what the AI client sees when choosing arguments.

### Presets for list-tool patterns

Four presets bundle the property blocks every list tool repeats. They live in `Magebit\Mcp\Model\Tool\Schema\Preset\`:

```php
use Magebit\Mcp\Model\Tool\Schema\Preset\{Filters, Sort, Pagination, FieldSelection};

public function getInputSchema(): array
{
    return Schema::object()
        ->with(Filters::describing(
            'Filter clauses. Built-in keys: status, state, store_id, website_id.'
        ))
        ->with(Sort::fields(
            OrderSearchCriteriaBuilder::SORTABLE_FIELDS,
            defaultField: 'created_at',
            defaultDirection: 'desc'
        ))
        ->with(Pagination::maxPageSize(OrderSearchCriteriaBuilder::MAX_PAGE_SIZE))
        ->with(FieldSelection::default())
        ->string('store_id', fn ($s) => $s->description('Limit to a single store view id.'))
        ->toArray();
}
```

Presets implement `Magebit\Mcp\Model\Tool\Schema\SchemaContribution`. Ship your own with a `Vendor\Module\Mcp\Schema\Preset` namespace if you have cross-tool patterns inside a single domain module.

### Escape hatch

Anything the typed DSL cannot express (an open-bag object whose keys aren't known in advance, an exotic keyword, composition for a genuinely polymorphic argument) can be injected via `ObjectBuilder::rawProperty()`:

```php
Schema::object()
    ->rawProperty('filters', [
        'type' => 'object',
        'description' => 'Open-ended filter bag.',
    ])
    ->toArray();
```

Raw schemas still flow through `SchemaSanitizer` so stray composition keywords get stripped with a logged warning — prefer fixing the schema to taking the warning. Argument validation runs against this same sanitized schema — the one `tools/list` serves over the wire — so `oneOf` / `allOf` / `anyOf` are always stripped before validation and must not be relied on for enforcement.

## Step 2 — Declare the ACL resource

Every tool MUST declare its own ACL resource under a node that's NOT a descendant of `Magento_Backend::admin`'s default wide-allow resources. For clarity, group MCP tool resources under a top-level `mcp` node:

```xml
<!-- Vendor/Module/etc/acl.xml -->
<resource id="Magento_Backend::admin">
    <resource id="Magento_Backend::system">
        <resource id="Vendor_Module::mcp" title="Vendor MCP" sortOrder="250">
            <resource id="Vendor_Module::mcp_tool_catalog_product_get"
                      title="Tool: Get Product"
                      sortOrder="10"/>
        </resource>
    </resource>
</resource>
```

Admins granted this resource — and tokens minted for them — see the tool in `tools/list`; admins without it see an empty list (and `tools/call` fails with `-32004`).

> ACL resource IDs follow the XSD's letter-digit-underscore-colon-colon grammar. Dots in the MCP *tool name* (`catalog.product.get`) map to underscores in the ACL resource id (`mcp_tool_catalog_product_get`).

## Argument-dependent ACL — `ContextualAclAwareInterface`

`UnderlyingAclAwareInterface` returns one fixed resource, which is enough when a tool always wraps the same Magento service. It is not enough when the required permission depends on what the caller asked for — a config writer targeting `tax/calculation/…` needs `Magento_Tax::config_tax`, and the very same tool targeting `payment/…` needs the payment section's own `<resource>`.

Implement `Magebit\Mcp\Api\ContextualAclAwareInterface` alongside `ToolInterface` on the same class:

```php
class ConfigSet implements ToolInterface, ContextualAclAwareInterface
{
    /**
     * @param array $arguments
     * @phpstan-param array<string, mixed> $arguments
     * @return array<int, string>
     */
    public function getContextualAclResources(array $arguments): array
    {
        $path = $arguments['path'] ?? null;
        if (!is_string($path)) {
            return [];
        }
        $resource = $this->sectionResourceResolver->resolve($path);

        return $resource === null ? [] : [$resource];
    }
}
```

What the dispatcher does with the return value:

- **Every** entry must pass `AclChecker::isAllowed()` for the calling admin's role. The first failure short-circuits with `-32004 FORBIDDEN` and the message *"Your admin role does not permit the Magento section this call targets."*
- The gate runs **after** the tool's own ACL and any underlying ACL, and **before** input-schema validation. Arguments are coerced but not yet validated, so `$arguments['path']` may be missing, an `int`, or an array — narrow before use, as above.
- **Never throw.** A throw, a blank string, or a non-string entry is treated as a hard deny (`-32004`, with the distinct message *"Could not determine which Magento permission this call requires…"*) and logged to `var/log/magebit_mcp.log`. `['']` is **not** equivalent to `[]`.
- `[]` means "no extra gate" — the call proceeds on the strength of the tool's own ACL alone. Return it only when the tool itself refuses that input in `execute()`; otherwise the gate silently disappears. `Tool/System/ConfigSet` is the worked example: it returns `[]` for a config section that declares no `<resource>` (resolution must not throw), and `execute()` refuses that path outright, exactly as `Structure\Element\Section::isAllowed()` refuses it in the admin UI.
- The resolver is called **once per tool call** with no caching in the dispatcher. Memoise inside your implementation if resolution is expensive.

## Refusing a call at run time — `ForbiddenException`

The ACL gates run before `execute()` and cannot see an entity's store or website. When `execute()` finds that the caller may not act on the entity, throw `Magebit\Mcp\Exception\ForbiddenException`:

```php
use Magebit\Mcp\Exception\ForbiddenException;

if (!$this->scopeChecker->canEditStore($admin, $page->getStoreId())) {
    throw new ForbiddenException(
        'This page belongs to a store view outside your admin scope.',
        ['reason' => 'scope', 'page_id' => (int) $page->getId()]
    );
}
```

For a missing permission, pass `['reason' => 'acl', 'resource' => 'Vendor_Module::resource_id']`.

The client gets `-32004 FORBIDDEN` with your message, and `$data` as `error.data` (omitted when empty). The call is audited like an ACL refusal and not logged. Both reach the client verbatim, so keep internals out of them.

- **`ForbiddenException`**: a scope or permission refusal.
- **Soft error (`isError: true`)**: the call was allowed but cannot be done, for example a missing entity or an unmet precondition.
- **`LocalizedException`**: `-32011` with its message. Any other exception is `-32011` with a generic message and is logged.

## Tools that need an optional module — `AvailabilityAwareInterface`

A tool that wraps an optional module (one that may be missing or disabled on a store) should implement `Magebit\Mcp\Api\AvailabilityAwareInterface` next to `ToolInterface`:

```php
use Magebit\Mcp\Api\AvailabilityAwareInterface;

public function isAvailable(): bool
{
    return $this->moduleManager->isEnabled('Vendor_OptionalFeature');
}
```

While `isAvailable()` returns `false` the tool counts as not installed, for every role: `tools/list` hides it and `tools/call` answers `-32010 TOOL_NOT_FOUND` ("Tool \"…\" is not registered."), the same answer as an unregistered or admin-disabled tool. The check runs before the token scope and ACL gates, so the client is never told that the admin role is the problem. `ToolInterface` is unchanged; tools that do not implement the interface are always available.

A tool whose `getUnderlyingAclResource()` returns a resource that no `acl.xml` declares gets the same answer: no role can hold an undeclared resource, so the tool cannot run for anyone. Older children use this to hide a tool while its module is off; prefer the interface in new code. `magebit:mcp:tools:validate-acl` still lists such resources as not resolving.

## Step 3 — Register the tool with the MCP registry

```xml
<!-- Vendor/Module/etc/di.xml -->
<type name="Magebit\Mcp\Model\Tool\ToolRegistry">
    <arguments>
        <argument name="tools" xsi:type="array">
            <item name="catalog.product.get" xsi:type="object">Vendor\Module\Mcp\Tool\ProductGet</item>
        </argument>
    </arguments>
</type>
```

The array key is informational — the registry keys by `$tool->getName()` and enforces uniqueness at construction time. A duplicate registration (same `getName()` from two classes) fails at `setup:di:compile`.

## Registering a domain label (optional)

The first dotted segment of a tool name is its **domain** (`catalog.product.get` → `catalog`). The domain drives two presentation surfaces: the `Domain: Title` prefix on `tools/list` display titles, and the grouping in the OAuth consent tree. `Magebit\Mcp\Model\Util\ToolDomain` resolves a domain key to its label from a DI-injected map, falling back to `ucfirst()` for anything unmapped — so a new domain works out of the box (`inventory` → "Inventory").

Register a label only when `ucfirst()` gets it wrong (acronyms, special casing). The `labels` argument is a merged array, so your `di.xml` adds to the core map without replacing it:

```xml
<!-- Vendor/Module/etc/di.xml -->
<type name="Magebit\Mcp\Model\Util\ToolDomain">
    <arguments>
        <argument name="labels" xsi:type="array">
            <item name="msi" xsi:type="string">MSI</item>
        </argument>
    </arguments>
</type>
```

A later-loaded module reusing an existing key (e.g. `cms`) overrides it; order follows `module.xml` `<sequence>`.

## Step 4 — Run `bin/magento magebit:mcp:tools:validate-acl`

This console command walks every registered tool and confirms:

1. Its `getAclResource()` resolves against the loaded ACL tree.
2. Its `getName()` matches the MCP tool-name regex `^[a-z][a-z0-9_]*(\.[a-z][a-z0-9_]*)+$`.

If you see `UNKNOWN ACL RESOURCE`, your `acl.xml` didn't load — re-run `bin/magento setup:upgrade` and `bin/magento cache:clean config`.

## Hooking into the call lifecycle

For cross-cutting behavior (result masking, custom audit sinks, bespoke throttling on top of the shipped limiter) subscribe to the events:

- `magebit_mcp_tool_call_before` — params: `tool`, `arguments`, `admin_user`, `token`
- `magebit_mcp_tool_call_after` — params: `tool`, `arguments`, `result`, `exception`, `duration_ms`, `admin_user`, `token`

Example:

```xml
<!-- Vendor/Module/etc/events.xml -->
<event name="magebit_mcp_tool_call_before">
    <observer name="vendor_module_audit_sink"
              instance="Vendor\Module\Observer\StreamMcpToolCallToSiem"/>
</event>
```

Observers must treat the event params as read-only. Arguments have already been redacted for audit purposes upstream; mutating them mid-flight causes the audit row to disagree with what the tool actually ran on.

## Swapping the rate limiter

The module ships `Magebit\Mcp\Model\RateLimiter\ConfigurableRateLimiter` — a fixed-window-per-minute limiter that keys counters per `(admin_user_id, tool_name)` via Magento's cache frontend. It is wired through the `Magebit\Mcp\Api\RateLimiterInterface` DI preference and configured from Stores → Configuration → Magebit → MCP Server → **Rate Limiting**. Default: off, so existing deployments retain unlimited throughput until an operator opts in.

To supply a different algorithm (sliding-window log, token bucket, Redis `INCR` with atomic semantics, …), implement `RateLimiterInterface::check()` and override the preference:

```xml
<!-- Vendor/Module/etc/di.xml -->
<preference for="Magebit\Mcp\Api\RateLimiterInterface"
            type="Vendor\Module\Model\RateLimiter\MyRateLimiter"/>
```

Throw `Magebit\Mcp\Exception\RateLimitedException($message, $limit, $retryAfterSeconds)` from `check()` to surface as a `-32013 RATE_LIMITED` JSON-RPC error with `data.limit` and `data.retry_after_seconds`. To disable the interface entirely (e.g. in a test environment) swap in `Magebit\Mcp\Model\RateLimiter\NoOpRateLimiter`, which is retained as the documented escape hatch.

## Write tools

To ship a write tool, return `WriteMode::WRITE` from `getWriteMode()`. The dispatcher then checks:

- `magebit_mcp/general/allow_writes` is `1` in the Magento config (global kill-switch).
- The acting token has `allow_writes = 1`.

Both must pass; either fails → `-32012 Write not allowed`, with `error.data.reason` = `store_setting` (the config switch, checked first) or `token`.

Write tools SHOULD return `getConfirmationRequired(): true` so MCP clients that support user confirmation (Claude Desktop does) prompt the human before executing. Read tools return `false`. See `Magebit_McpOrderTools` for a canonical example of both.

## Changes with a preview, apply and revert

A tool that changes store data can use the shared change flow instead of writing in its own call: a preview tool saves a pending change, `change.apply` applies it once, every applied change is recorded in **System > MCP > Changes**, and `change.revert_preview` with `change.apply` reverts it. A module adds one handler and one preview tool.

**1. The handler.** Implement `Magebit\Mcp\Api\ChangeHandlerInterface`:

- `getAclResources()`: the Magento resources of the Admin action it mirrors. `change.apply` checks them again under the user's current role.
- `AppliedChangeResolverInterface` (optional): `resolveChanges()` replaces values the preview could not know, such as the ID of a record the change creates, from the snapshot taken right after the apply. The stored and returned changes use the result.
- `getLockNames()`: named locks taken before the transaction, in the order returned. Return them in the order other code takes the same locks.
- `snapshot()`: a fresh read of every field the change writes and every input its outcome depends on. Read the main rows with `SELECT ... FOR UPDATE`, in a fixed order. A row that does not exist cannot be locked, so check such an input again in `apply()`.
- `diff()`: the `{record, field, old, new}` lines, computed from that snapshot alone. Throw `ValidationException` when the snapshot no longer supports the payload.
- `getRevertRefusal()`: why the change cannot be reverted, or null. A change is reversible only when `restore()` gives every record exactly its before value.
- `apply()` and `restore()`: they run inside the transaction that `change.apply` opens. Do not open another one. `Magebit\Mcp\Api\Data\ChangeActor` names the user, the client and the reverted change for your history entries.

Register it under its entity type:

```xml
<type name="Magebit\Mcp\Model\Change\ChangeHandlerPool">
    <arguments>
        <argument name="handlers" xsi:type="array">
            <item name="my_entity" xsi:type="object">Vendor\Module\Model\Change\MyEntityHandler</item>
        </argument>
    </arguments>
</type>
```

**2. The preview tool.** A `WriteMode::READ` tool that validates its arguments, puts everything the outcome depends on into a payload, and calls the planner. It returns `valid: false` with the reasons when its validation fails, and calls no planner.

```php
public function execute(array $arguments): ToolResultInterface
{
    // ... validate $arguments, build $payload
    $plan = $this->planner->plan($this, 'my_entity', $entityId, $payload); // Magebit\Mcp\Api\ChangePlannerInterface
    return ToolResult::text(json_encode($plan, JSON_THROW_ON_ERROR));
}
```

Implement `UnderlyingAclAwareInterface` and `ContextualAclAwareInterface` on it so the Magento permissions are checked at the preview too. The plan holds `change_id`, `expires_at`, `reversible`, `revert_refusal` and `changes`.

The flow binds a pending change to the Admin user and the OAuth client (or the token, for a connection created in the Admin) of the preview, for 15 minutes. `change.apply` refuses a record that changed since the preview.

## Using uploaded images in a change

Staff upload an image with a link from `media.image.upload_link` and give the `upload_id` to your preview tool. The image is stored under `pub/media/mcp/pending/` and changes nothing until your change is applied. Use `Magebit\Mcp\Api\ImageUploadsInterface`:

```php
// In the preview tool, with the calling user's ID:
$upload = $this->imageUploads->find($uploadId, $adminUserId);
if ($upload === null) {
    // unknown ID, or another user's upload
}
if (!$upload['usable']) {
    // older than the upload link lifetime: ask for a new upload
}
$payload['image'] = $upload['path']; // relative to the media directory; also `format`, `size`, `uploaded_at`

// In the handler's apply():
$url = $this->imageUploads->copyToApplied($payload['image']); // '/mcp/applied/...'
```

`copyToApplied()` copies the file to `pub/media/mcp/applied/` unless its copy exists, keeps the pending file and throws a `LocalizedException` when the pending file is gone, so the apply rolls back and the user previews again. Applied copies are never deleted, so a revert can show them again. A module that keeps images in storage of its own, such as a product's media gallery, can copy the pending file there directly instead. Pending files are deleted at a later upload once they are older than 180 minutes, so a preview made from a usable upload can still be applied.

## Testing a tool locally

```bash
# From a token with the right ACL:
curl -s -X POST http://<host>/mcp \
  -H 'Content-Type: application/json' \
  -H 'Authorization: Bearer <token>' \
  -H 'Mcp-Protocol-Version: 2025-06-18' \
  -d '{"jsonrpc":"2.0","id":1,"method":"tools/call",
       "params":{"name":"catalog.product.get","arguments":{"sku":"24-MB01"}}}'
```

The response envelope follows [MCP 2025-06-18 §Tools](https://modelcontextprotocol.io/specification/2025-06-18/server/tools):

```json
{
  "jsonrpc": "2.0",
  "id": 1,
  "result": {
    "content": [{ "type": "text", "text": "{...}" }],
    "isError": false
  }
}
```
