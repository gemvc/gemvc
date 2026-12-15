# Develop with GEMVC Mesh

**Audience:** application developers and AI assistants.  
**Status:** Technical Preview. Published packages are installable. This is not a production-capacity claim.

Mesh is an optional set of PHP packages for authenticated calls between services. The GEMVC application framework does not require it. A normal GEMVC API stays four layers — API, Controller, Model, Table — and does not gain a routes file because Mesh is installed.

Older files in this folder (`ARCHITECTURE.md`, `ROADMAP.md`, `DEVELOPMENT-HANDOVER.md`, `PROJECT-STATUS.md`) record Phases 0–6. Their version tables stop at mesh-http 0.2.1 and describe documentation federation as not started. Use this guide for current work.

## Two trust systems

| | Family HMAC | GEMVC Mesh |
| --- | --- | --- |
| Packages | `gemvc/library`, `gemvc/http-client` | `gemvc/mesh-*` |
| Credential | `GEMVC_INTERNAL_SECRET` | RS256 workload membership |
| Call | `requireInternalService()` and `ServiceCall::to(...)->withInternalTrust()->run()` | `gemvc/mesh-http` |
| When | Services you operate as one family | Independently enrolled Mesh workloads |

Do not send a family HMAC where a Mesh workload proof is required. Do not send a Mesh proof where the API expects `requireInternalService()`.

`gemvc/http-client` is the family and application HTTP client. Mesh HTTP does not use it. `CurlHttpTransport` in `gemvc/mesh-http` sends the Mesh request.

## Install only what the service needs

`gemvc/library` has no Mesh dependency. Add packages in the application `composer.json`.

| Need | Package | Published |
| --- | --- | --- |
| Shared types | `gemvc/mesh-contracts` | 0.4.2 |
| Enrollment, RS256, workload authentication | `gemvc/mesh-identity` | 0.1.3 |
| Authenticated HTTP between workloads | `gemvc/mesh-http` | 0.2.2 |
| Local registry of signed service and instance records | `gemvc/mesh-registry` | 0.1.0 |
| Optional replication of those records | `gemvc/mesh-sync` | 0.1.0 |
| GEMVC JWT as a Mesh user authenticator | `gemvc/mesh-auth-gemvc` | 0.1.0 |
| Optional ingress gateway | `gemvc/mesh-aggregator` | 0.1.0 |
| OpenAPI JSON for an explicit endpoint list | `gemvc/documentation` | 1.3.0 |
| Fetch or catalog another service's OpenAPI JSON | `gemvc/mesh-docs` | 0.2.0 |

```bash
composer require gemvc/mesh-contracts:^0.4.2 gemvc/mesh-identity:^0.1.3 gemvc/mesh-http:^0.2.2
```

Add `gemvc/mesh-docs:^0.2.0` only when this process retrieves another service's OpenAPI document. Add `gemvc/documentation:^1.3.0` only when this process generates that JSON. Add registry, sync, or aggregator only when this process performs that job.

PHP is `>=8.2`. Mesh HTTP and mesh-docs also require `ext-curl` and `ext-openssl`.

## What stays in the application

Business URLs stay `/api/{Service}/{method}` on Apache, Nginx, and FrankenPHP, and the configured section numbers on OpenSwoole. Mesh does not replace `ApiService`, `ProtectedApiService`, schemas, or `Table`.

A Mesh workload identity is not the application's user JWT. `gemvc/mesh-auth-gemvc` is the optional adapter when a GEMVC JWT must become a Mesh user. Original bearer tokens are not forwarded on Mesh calls.

## Call another workload

Use `Gemvc\Mesh\Http\Invoke\HttpSynchronousInvoker` with a destination that is already a verified instance. The invoker checks membership and revocation through `DestinationTrust` before the request bytes are sent. A cached registry view does not authorize the send.

`TransportPolicy` is local operator configuration:

- `allowPlainHttp` must be true before a `http://` destination is attempted. Plain HTTP is still not confidential.
- `allowedPeerAddresses`, when non-empty, pins the connected addresses. A DNS name gets one resolve entry containing every pin. A literal address must already be canonical and listed. An empty pin list still allows a Docker name or an explicitly authorized private address.
- Hosts that libcurl would treat as numeric, but that are not canonical IPv4, are rejected before a socket opens. Examples: `127.1`, `0177.0.0.1`, `0x7f.0.0.1`.

`CurlHttpTransport` does not follow redirects, does not disable TLS verification, and does not honor `HTTP_PROXY`. The default response body cap is 5 MiB. A caller may set a lower per-request cap. Response headers are capped at 64 KiB in total. The final response headers are separate from interim responses and trailers.

A request proof does not authenticate the response. The responder signs a response statement. `HttpResponseVerifier` checks that statement after the body arrives.

Package detail: [mesh-http `docs/HTTP.md`](https://github.com/gemvc/mesh-http/blob/main/docs/HTTP.md). Wire fields: [mesh-contracts `docs/WIRE.md`](https://github.com/gemvc/mesh-contracts/blob/main/docs/WIRE.md).

## Publish one service's OpenAPI document

Generation and retrieval are different packages.

`gemvc/documentation` builds JSON for endpoints the application names. It does not know Mesh.

```php
use Gemvc\Documentation\ApiDocGenerator;
use Gemvc\Documentation\OpenApiJsonPublisher;
use Gemvc\Documentation\PublicationScope;
use Gemvc\Documentation\PublishedEndpoint;

$docs = (new ApiDocGenerator())->generate();
$json = OpenApiJsonPublisher::publish(
    $docs,
    new PublicationScope(
        new PublishedEndpoint('Invoice', 'create'),
        new PublishedEndpoint('Invoice', 'list'),
    ),
    'Invoice',
    '2026.1',
);
```

`$version` is `info.version` in the document. It is not the Composer package version. The media type is `application/vnd.oai.openapi+json`. The publisher does not fetch `$ref` URLs.

`gemvc/mesh-docs` serves and retrieves that JSON. A `DocumentationDescriptor` names the service, a relative path such as `/docs/openapi.json`, the API version, and the OpenAPI version. The descriptor is not authorization and it is not an absolute URL.

On the publishing service:

1. Authenticate the caller as a Mesh workload.
2. Call `DocumentationPublicationGuard::assertMayRead()`. Workload visibility requires the caller to be on `DocumentationAccessList`. Public visibility still requires an authenticated workload and the operator flag `publicPublicationEnabled`.
3. Build `PublicationChannel` from the socket you accepted: `localTlsListener()` or `localCleartextListener()`. `X-Forwarded-Proto` and `Forwarded` are not that socket.
4. Workload-restricted documents require HTTPS. RS256 does not encrypt the bytes.
5. Sign the response with `DocumentationResponseSigner`.

The OpenAPI body stays on the service. The registry does not store it.

## Retrieve and catalog documents

`DirectDocumentationRetriever` GETs one document from a `DirectDocumentationPeer`. The peer is an operator-verified `NetworkId`, `InstanceRecord`, `TransportPolicy`, and `DocumentationDescriptor`. The retriever joins the descriptor path to the instance origin. It does not accept a caller-supplied URL.

The documentation body cap is 1 MiB. The response must authenticate. When the descriptor has a fingerprint, the body must match it. The JSON must be one OpenAPI object whose `openapi` and `info.version` match the descriptor.

`DocumentationCatalog` collects several of those documents. It uses the same retriever.

```php
use Gemvc\Mesh\Docs\Catalog\DocumentationCatalog;

$catalog = new DocumentationCatalog($retriever, $clock);
$result = $catalog->collect($networkId, [$billingPeer, $ledgerPeer]);
```

- An empty peer list is a complete empty catalog. It does not mean the network has no other services.
- A failed peer leaves the documents that already succeeded in `$result->documents`. `$result->complete` is false.
- Documents are ordered by service id.
- The same peer twice is fetched once. Two different instances or descriptors for one service id are a conflict: neither document is kept.
- A peer whose network is not `$networkId` is not fetched.
- Defaults are 16 peers, 4 MiB across documents, 10 seconds for the whole build, and 2 seconds for each peer. The build clock is shared, so a slow peer reduces the time left for the next one.
- `$result->federatedDocument()` returns a `FederatedDocument` only when the catalog is complete and has at least one document. That value is still a list of separate documents. It is not a merged OpenAPI specification.

`collectFromRegistry()` is optional. Pass a `RegistryReader`, the descriptors you already hold, and the `TransportPolicy` for each instance. The registry lookup supplies the single current instance. It does not supply the descriptor, the path, or the address pin. Zero instances, or more than one, produces a diagnostic and no fetch. An empty descriptor set does not call the registry.

Diagnostics contain a service id, when the caller already selected that service, and a `DocumentationCatalogFailure` name. They do not contain URLs, document bytes, or fingerprints.

## Registry and sync

Use them when instances must be discovered or replicated. Business calls still go directly from the caller to the destination after that discovery. Sync does not rebroadcast a change it received. It does not replicate OpenAPI bodies or catalogs.

`RegistryWriter::registerService()` takes a signed service definition, manifest version 2. Do not add a documentation argument to that method and do not invent manifest version 3.

## Rules for AI assistants

- Read this guide, then the README and PHPDoc of the package you will change. Do not invent Mesh behavior from Laravel, Symfony, or the family HMAC client.
- Do not add `gemvc/mesh-*` to `gemvc/library`.
- Do not route Mesh document fetches through `gemvc/http-client` or `HttpSynchronousInvoker`. Documentation paths are not service-invocation endpoints. Use `DirectDocumentationRetriever`.
- Do not merge OpenAPI documents, fetch external `$ref` URLs, or cache document bytes beyond the single catalog build.
- Do not treat `DocumentationDescriptor` visibility, a registry record, or a cached catalog as authorization. Authorization is checked on that retrieval.
- Do not store OpenAPI bodies in the registry.
- Keep PHPStan level 9 in Mesh packages. Do not silence it with `@phpstan-ignore`.
- Mesh packages are Technical Preview. Do not describe a laboratory run or a unit suite as production qualification.
- Change a package only when the task is about that package. A documentation change in this file does not authorize a release.

## Where to read next

| Question | Document |
| --- | --- |
| HTTP binding, pins, response proof | [mesh-http `docs/HTTP.md`](https://github.com/gemvc/mesh-http/blob/main/docs/HTTP.md) |
| Descriptor fields | [mesh-contracts `docs/DOCUMENTATION.md`](https://github.com/gemvc/mesh-contracts/blob/main/docs/DOCUMENTATION.md) |
| Wire format | [mesh-contracts `docs/WIRE.md`](https://github.com/gemvc/mesh-contracts/blob/main/docs/WIRE.md) |
| Phases 0–6 record | [ARCHITECTURE.md](ARCHITECTURE.md) |
| Deferred Fast Internal Trust | [DEFERRED-IMPROVEMENTS.md](DEFERRED-IMPROVEMENTS.md) |
| Application framework | [../ai/INDEX.md](../ai/INDEX.md) |
