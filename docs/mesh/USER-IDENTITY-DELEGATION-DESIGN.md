# GEMVC Mesh — External user authentication and secure identity delegation

**Status:** Implemented and published as additive contracts `0.4.1`, identity `0.1.3`, http `0.2.1`, plus Phase 6D library `5.22.5` and `gemvc/mesh-auth-gemvc` `0.1.0`. This file is the design record. Aggregator 0.1.0 is published as an optional ingress gateway.  
**Date:** 14 December 2026.  
**Published sources:** library `5.22.5` `c77090c`, contracts `0.4.1` `04d7977`, identity `0.1.3` `f700ecb`, http `0.2.1` `592ccce`, registry `0.1.0` `30e1240`, sync `0.1.0` `eb3ba45`, adapter `0.1.0` `52f967d`, aggregator `0.1.0` `3810477`.  
**Permanent index:** [ARCHITECTURE.md](ARCHITECTURE.md). This file is the Phase 6 design record. It is **not** an open proposal. Remaining phases: [ROADMAP.md](ROADMAP.md).

Owner-approved direction (Phase 6A accepted): Option C; **D2 Delegator Grant**; no bearer forwarding; independent user and workload identities; existing RS256 only; no library JWT changes; ingress allowlist; multi-hop **disabled** (`hop_limit` must be `0`).

This document does not change published packages. Fast Internal Trust remains deferred. `mesh-aggregator` 0.1.0 is the optional HTTP Aggregator.

The pre-release plan described dependents as `gemvc/mesh-contracts` `^0.4` (`>=0.4.0 <0.5.0`), `gemvc/mesh-identity` `^0.1.2` (`>=0.1.2 <0.2.0`), and `gemvc/mesh-http` `^0.2.0` (`>=0.2.0 <0.3.0`). That plan is not the published closure.

Published production constraints, read from package `composer.json` on 2026-12-14:

- `gemvc/mesh-identity` 0.1.3 requires `gemvc/mesh-contracts` `^0.4.1`. That caret rejects 0.4.0.
- `gemvc/mesh-http` 0.2.1 requires contracts `^0.4.1` and identity `^0.1.3`.
- `gemvc/mesh-aggregator` 0.1.0 requires contracts `^0.4.1`, identity `^0.1.3`, and http `^0.2.1`.
- `gemvc/mesh-registry` 0.1.0 and `gemvc/mesh-sync` 0.1.0 still require contracts `^0.4` and identity `^0.1.2`. Sync also requires registry `^0.1`.

**0.5.0 / identity 0.2.0 / http 0.3.0** stay outside these carets. A successful Composer solve is not, by itself, behavioral qualification. S5 on 2026-12-14 installed and ran the existing Registry and Sync suites for three resolvable pairs: contracts 0.4.0 with identity 0.1.2, contracts 0.4.1 with identity 0.1.2, and contracts 0.4.1 with identity 0.1.3. Those suites passed. Contracts 0.4.0 with identity 0.1.3 does not resolve, because identity 0.1.3 requires contracts `^0.4.1`. That is the tested scope. It is not unlimited backward compatibility, and it is not a distributed Mesh qualification. The production constraints stay `^0.4` and `^0.1.2` on Registry and Sync.

---

## 1. Executive summary

The next sentences are the design-time gap. The status header is the published result: delegation shipped in contracts 0.4.1, identity 0.1.3, and http 0.2.1.

Workload authentication is implemented. At design time, user identity on the Mesh hop was not. A valid workload JWS **must never** be treated as a user.

**Proposed contract (additive, no NodeCapability enum change):**

1. **Delegator Grant** — issuer-signed `SignedDocument` (same detached RS256 as membership). Binds one member credential to max permissions, trusted user issuers, destination/operation allowlists, tenant cap, TTL cap, `hop_limit=0`. Configuration cannot create a grant.
2. **User Delegation Statement** — compact RS256 JWS signed by the **member** key named in the grant (same primitive as `WorkloadProof`). Short-lived (default 60s, never above grant cap, never after source user `exp`, grant `not_after`, or membership `not_after`).
3. **Binding profiles** — workload-only keeps domain `http` and the **exact 9-field list** of mesh-http 0.2.0. Delegated hops use a **distinct** domain `http-delegation` plus grant and statement digests. Mixed headers fail closed (downgrade/substitution).
4. **In-process types reused** — after verify, destination builds existing `VerifiedUserContext` (roles = statement scope), existing `VerifiedWorkloadContext`, existing `DelegatedUserContext`. New sibling `VerifiedUserDelegation` carries tenant/exp/grant id for the application without mutating those three classes.
5. **Confidentiality** — user-delegated Mesh hops require HTTPS in the default profile. Workload-only may still use explicit `allowPlainHttp`.
6. **Revocation** — grant revoke is issuer-signed and **not** a user-session list. Mesh Sync membership `ChangeKind::Revoke` is not a user directory. User session death is ingress + TTL.

**Do not release contracts 0.5.0 for this feature.** See § Composer matrix.

---

## 2. Identity categories

These are distinct. None implies another.

| # | Category | Existing representation | Notes |
|---|---|---|---|
| 1 | Network | `Gemvc\Mesh\Contracts\Identity\NetworkId` | Scoped on membership and workload proof `net`. |
| 2 | Logical service | `ServiceId` | Registry and routing key. |
| 3 | Service instance | `InstanceId` | One process/container of a service. |
| 4 | Workload | `MembershipCredential` + `VerifiedWorkloadContext` + `WorkloadProof` | RS256 member key. Implemented in mesh-identity `0.1.2`. |
| 5 | External user | GEMVC `JWTToken` / future OIDC; Mesh `VerifiedUserContext` after `UserAuthenticator` | Provider-specific until the adapter maps it. |
| 6 | Delegated user | `DelegatedUserContext` (`user` + `presenter`) | In-process only. No wire. |
| 7 | Machine-to-machine (family) | Library `InternalTrust` HMAC (`GEMVC_INTERNAL_SECRET`) | **Not** Mesh. Orthogonal to RS256 workload proofs. |
| 8 | Tenant / organization | GEMVC JWT optional `company_id`, `branch_id` | **Absent** from `VerifiedUserContext` and Mesh membership. |

A valid workload is not a user. A valid user is not a Mesh member. Authentication (`UserAuthenticator` / `WorkloadAuthenticator`) is not authorization (`PermissionEvaluator` + application resource checks). A service acting for a user **keeps** its own workload proof.

---

## 3. GEMVC authentication inventory (library 5.22.4)

Inspected under `/Users/ali/projects/gemvc/src/`. Reuse these **without a second JWT library**.

| Concern | Location | What exists |
|---|---|---|
| Mint + verify | `src/http/JWTToken.php` | `createAccessToken()`, `createRefreshToken()`, `createLoginToken()` (HS256); `createAsymmetricAccessToken()` / `createAsymmetric()` (RS256). `verify(?string): false\|JWTToken`. |
| HS256 verify | `src/http/Auth/Hs256TokenVerifier.php` `decode(string): \stdClass` | `firebase/php-jwt` `JWT::decode` with `TOKEN_SECRET`. Algorithm fixed HS256. |
| RS256 verify | `src/http/Auth/Rs256TokenVerifier.php` `decode(string): \stdClass` | `TOKEN_PUBLIC_KEY` or `TOKEN_PUBLIC_KEY_PATH`. Algorithm fixed RS256. |
| Verifier swap | `src/http/Auth/TokenVerifierInterface.php`, `TokenVerifierFactory.php` | `setDefault()` for JWKS/OIDC **packages** (hook only; no OIDC implementation in library). `TOKEN_VERIFY_ALG` `HS256`\|`RS256`. No HS256↔RS256 fallback. |
| Request auth | `src/http/Components/RequestAuthTrait.php` | `auth(?array $authRules = null): bool`, `authenticate()`, `authorize(JWTToken, array): bool`, `userId()`, `userRole()`, `getJwtToken()`, `setJwtToken()`. |
| Service gate | `src/core/ApiServiceSharedTrait.php` `requireAuth(?array $roles = []): void` | Throws `AuthException`. |
| Whole-service auth | `src/core/ProtectedApiService.php` | Constructor calls `requireAuth($roles)`. |
| Family M2M | `src/core/InternalTrust.php` | HMAC-SHA256 over `METHOD\npath\ntimestamp\nbody_hash`. Headers `x-gemvc-internal-timestamp`, `x-gemvc-internal-signature`. Not Mesh. |
| HTTP 401/403 | `RequestAuthTrait`: missing token → 401; invalid token → 403; wrong role → 403. `AuthException` in `src/core/AuthException.php`. | |
| Access / refresh / login | Distinct `type` claim. TTLs: `ACCESS_TOKEN_VALIDATION_IN_SECONDS` (300), `REFRESH_TOKEN_VALIDATION_IN_SECONDS` (3600), `LOGIN_TOKEN_VALIDATION_IN_SECONDS` (604800). Example login: `src/startup/common/init_example/model/UserModel.php`. | |
| Claims minted | `buildPayloadArray()`: `token_id`, `user_id`, `company_id`, `employee_id`, `iss`, `iat`, `exp`, `type`, `payload`, `role`, `role_id`, `branch_id`. | **No `aud`.** |
| Issuer check | `claimsAreAcceptable()`: requires numeric `user_id` > 0 and `exp` > now; `iss` only if `TOKEN_ISSUER` is set and not `"undefined"`. | |
| Audience check | **Not implemented** in `JWTToken`. PHPDoc on `UserAuthenticator` already notes this. | |
| Roles | Single string `role`, comma-split in `authorize()`. Not a permission list. | |
| Tenant | Optional ints `company_id`, `branch_id`. Not Mesh types. | |
| Request state | `$request->token`, `$request->isAuthenticated`, `$request->isAuthorized`. | |
| Revocation | **No** token denylist. `ReplayGuard` PHPDoc (`mesh-contracts` `ReplayGuard.php`) states GEMVC `token_id` is **not** replay-checked. | |
| Key rotation | HS256: rotate `TOKEN_SECRET` (breaks existing tokens). RS256: `TOKEN_PRIVATE_KEY` / public path. Family HMAC: `GEMVC_INTERNAL_SECRET_PREVIOUS`. JWKS rotation: only if a custom `TokenVerifierInterface` is registered. | |
| Opaque tokens | **Not supported** by `JWTToken::isJWT()` (requires three segments). Introspection is not in the library. | |

**Reusable without modification:** `TokenVerifierInterface` + `TokenVerifierFactory::setDefault()` as the OIDC/JWKS plug; `JWTToken::verify()` for GEMVC-issued JWT; `requireAuth()` for standalone GEMVC apps that are **not** Mesh destinations.

**Must not reuse as Mesh workload auth:** `InternalTrust`, `JWTToken` user tokens (`VerifiedWorkloadContext` PHPDoc forbids it).

---

## 4. Mesh contract inventory (0.4.0)

| Type | File | Implemented? |
|---|---|---|
| `UserAuthenticator::authenticate(UnverifiedMaterial): VerifiedUserContext` | `mesh-contracts/src/Security/UserAuthenticator.php` | Interface only. `IMPLEMENTATIONS.md`: not built. |
| `WorkloadAuthenticator::authenticate(UnverifiedMaterial, WorkloadAuthenticationContext): VerifiedWorkloadContext` | `.../WorkloadAuthenticator.php` | **Yes:** `mesh-identity/src/Workload/Rs256WorkloadAuthenticator.php`. |
| `PermissionEvaluator::evaluate(user\|workload\|delegated, AuthorizationPolicy): AuthorizationDecision` | `.../PermissionEvaluator.php` | **Partial:** `mesh-http/src/Authorization/WorkloadPermissionEvaluator.php` — workload only; user/delegated → Deny. |
| `VerifiedUserContext` | `userId`, `issuer`, `roles` (non-empty, no `*`), `?audience` | No tenant, no permissions, no `exp`, no `tokenId`. |
| `VerifiedWorkloadContext` | `networkId`, `serviceId`, `instanceId`, `credentialId` | After successful workload auth. |
| `DelegatedUserContext` | `VerifiedUserContext $user`, `VerifiedWorkloadContext $presenter` | Pair only. No exp, scope, audience, tenant, jti. **No constructor from headers** (PHPDoc). |
| `AuthorizationPolicy` + `AuthRequirement` | `public`, `user`, `workload`, `user_and_workload` | Fail-closed: non-public needs explicit permission list; `*` rejected. **Do not add a parallel enum.** |
| `MembershipCredential` | network/service/instance, keys, `CapabilitySet`, window | `authorizes(NodeCapability)` only. No user-delegation flag. |
| `NodeCapability` | `business`, `aggregator`, `registry`, `discovery`, `synchronous_communication`, message/event, `synchronization`, `documentation` | **No** user-identity-issuer or delegator case. |
| `CapabilitySet::effective($installed, $enabled, $authorized)` | Config ∩ install ∩ membership | Configuration cannot add a capability absent from membership. |
| `SignedDocument` / `Signer` / `SignatureVerifier` | Detached compact JWS schema v1 | **Yes:** `Rs256Signer`, `Rs256SignatureVerifier`. |
| `ReplayGuard::accept(string $nonce, UtcTimestamp $seenAt)` | Process-local in identity | `InMemoryReplayGuard`. Lab uses file-backed copy. |
| `WorkloadAuthenticationContext` | expected network, audience, destination, now, optional `requestBinding` | Binding compared exactly. Headers are not arguments. |
| `InvocationRequest` | `subject` is `VerifiedUserContext\|VerifiedWorkloadContext\|DelegatedUserContext\|null` | **In-process.** Headers are unverified (`HeaderMap`). |
| `SynchronousInvoker::invoke(InvocationRequest): InvocationResponse` | **Yes:** `HttpSynchronousInvoker`. | Outbound `evaluate()` uses **local workload**, not `$request->subject` (`HttpSynchronousInvoker.php` lines 82–85). |
| `CanonicalBinding::digest($domain, $fields)` | Version 2 string `v2|{domain}|{sha256}` | Field list is adapter-owned. |
| `HttpRequestBinding::digest(...)` | method, destination, path, query, payload sha256, contentType, encoding, **schemaRef** | **No user, scope, tenant, delegation digest.** |
| `WorkloadProof` | compact RS256; claims `aud`, optional `bnd`, `dst`, `exp`, `iat`, `ins`, `jti`, `net`, `sub`, `svc` | Max TTL 3600s. |
| `HttpInboundAuthenticator::authenticate(ReceivedHttpRequest): VerifiedInboundCall` | Always requires exactly one `X-Gemvc-Workload-Token`. | Returns workload only (`VerifiedInboundCall` has no user). |
| `MeshHttpHeaders` | `WORKLOAD_TOKEN`, `RESPONSE_DOCUMENT`, `RESPONSE_SIGNATURE`, `SCHEMA_REF` | No user/delegation header. |
| `RouteResolver` | Aggregator consumer | Interface only. |
| `PayloadStatement` | message/event durable attribution | Not live HTTP user auth. Publication-time authorization is explicitly **later design** (`WIRE.md`, identity ARCHITECTURE). |
| `RevocationRecord` | `SubjectKind` credential \| instance \| service | Workload membership only. Not user sessions. |
| `EnrollmentAuthorizer::grant()` | identity, not a published contract | Sole source of authorized capabilities. |

`WIRE.md` invocation table: `Authorization` is required when policy is `user` or `user_and_workload`, treated as `UnverifiedMaterial` until `UserAuthenticator`. mesh-http **does not implement that row**.

HTTP CanonicalBinding field list in `WIRE.md` (method, destination, path, query, digest, contentType, encoding) is **behind** mesh-http 0.2.0, which already added **schema_ref** as field 9 (`HttpRequestBinding.php`, `docs/HTTP.md`). Version 1 `RequestBinding::encode()` in identity remains a different string and is rejected by `assertVersion2()`.

---

## 5. Compatibility-gap matrix

| Requirement | 0.4.0 / 0.1.2 / 0.2.0 | Gap |
|---|---|---|
| Distinguish user vs workload | Types exist | OK |
| Authenticate external user at ingress | `UserAuthenticator` interface | No implementation; no GEMVC adapter |
| Transport delegated user to destination | `DelegatedUserContext` in-process | No signed artifact, no header, invoker ignores `subject` |
| Destination independently verifies user | Destination verifies workload only | Missing delegation verifier + trusted delegator set |
| Bind user to this HTTP request | Binding covers method/path/query/payload/metadata | User, permissions, tenant **not** in digest |
| `user` / `user_and_workload` policies | Enum + `AuthorizationPolicy` | Evaluator always Deny for those cases |
| Public Mesh endpoint still workload-authenticated | Inbound always requires workload token | OK for Mesh hop |
| Public **internet** vs Mesh publication | `HttpEndpoint` has no `exposed`/`ingress` flag | Registry publication ≠ internet exposure |
| Delegation authority ≠ membership | `aggregator` capability exists | Too coarse; self-grant via config forbidden but no issuer-signed delegator grant |
| Tenant on Mesh user context | GEMVC `company_id` | Not on `VerifiedUserContext` |
| User permissions vs roles | Policy uses permission identifiers | User context has **roles** only; no mapping |
| Replay of user material | Workload `jti` + `ReplayGuard` | User JWT `token_id` not replay-checked; no delegation `jti` |
| User revocation | Workload revoke via Mesh Sync | Must **not** reuse Sync as a user DB |
| Opaque OAuth tokens | JWT-only library | Introspection strategy missing |
| Multi-hop | Architecture unspecified | Must not expand scope; first release can be one hop if types allow a later chain |
| RFC 8693 | None | GEMVC Auth is not an AS token-exchange endpoint |

---

## 6. Phase 6B — Final proposed contract (owner approval)

Approved: Option C, D2, no bearer forwarding, hop_limit 0, ingress allowlist, no library source change.

Do not add `NodeCapability` cases. Do not change `VerifiedUserContext`, `VerifiedWorkloadContext`, `DelegatedUserContext`, `UserAuthenticator`, `AuthorizationPolicy`, or `CanonicalBinding::digest` signatures. Add new types under `Gemvc\Mesh\Contracts\Delegation\`.

Proposed PHP below is **design**. It is not in the published trees.

### 6.1 Delegator Grant (immutable DTO)

Authority: the **same network issuer** that signs membership (`TrustAnchor` + `issuerKeyId`). A member key must not sign a grant. Local `.env` must not mint a grant.

```php
namespace Gemvc\Mesh\Contracts\Delegation;

use Gemvc\Mesh\Contracts\Identity\CredentialId;
use Gemvc\Mesh\Contracts\Identity\InstanceId;
use Gemvc\Mesh\Contracts\Identity\KeyId;
use Gemvc\Mesh\Contracts\Identity\NetworkId;
use Gemvc\Mesh\Contracts\Identity\ServiceId;
use Gemvc\Mesh\Contracts\Support\UtcTimestamp;

/**
 * Issuer-authorized permission for one member credential to mint user-delegation statements.
 * Holding this object is not verification. Verify the SignedDocument first.
 */
final readonly class DelegatorGrant
{
    public const VERSION = 1;

    public const DEFAULT_MAX_TTL_SECONDS = 60;

    public const ABSOLUTE_MAX_TTL_SECONDS = 300;

    /**
     * @param list<string> $trustedUserIssuers  non-empty; exact match to VerifiedUserContext::$issuer
     * @param list<string> $maxPermissions      non-empty; AuthorizationPolicy permission grammar; no *
     * @param list<string> $allowedDestinationServices  ServiceId values; empty = authorize no destination
     * @param list<string> $allowedOperations   "ApiService.apiMethod"; empty = authorize no operation
     */
    public function __construct(
        public string $grantId,
        public int $grantVersion,
        public NetworkId $networkId,
        public CredentialId $subjectCredentialId,
        public ServiceId $subjectServiceId,
        public InstanceId $subjectInstanceId,
        public KeyId $subjectPublicKeyId,
        public KeyId $issuerKeyId,
        public array $trustedUserIssuers,
        public array $maxPermissions,
        public array $allowedDestinationServices,
        public array $allowedOperations,
        public ?string $maxTenant,
        public int $maxTtlSeconds,
        public int $maxHopLimit,
        public UtcTimestamp $notBefore,
        public UtcTimestamp $notAfter,
    ) {
    }
}
```

Construction rules (fail closed):

- `grantVersion === 1`. `grantId` matches `Identifier`.
- `maxHopLimit === 0` in this release (reject any other value).
- `1 <= maxTtlSeconds <= 300`. Recommended issued value **60**.
- `notAfter` after `notBefore`. Empty destination or operation lists authorize **nothing**.
- `maxTenant` null ⇒ statements **must** omit tenant. Non-null ⇒ statements tenant must equal it. A delegator cannot invent or widen tenant.
- `maxPermissions` uses `AuthorizationPolicy` permission regex. No `*`.
- Subject fields bind the grant to **one** enrolled credential + member public key id. A rotated member key requires a **new grant**.

### 6.2 Delegator Grant wire schema

Detached `SignedDocument` (`schemaVersion` 1), signed with existing `Signer::sign($payloadJson, $issuerKeyId)` / `Rs256Signer`. Payload is UTF-8 JSON, **sorted keys**, `JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE`, no insignificant whitespace (same discipline as `PayloadStatement::canonicalJson()`).

```json
{
  "allowed_destination_services": ["sales", "inventory"],
  "allowed_operations": ["Sales.createOrder", "Inventory.checkStock"],
  "grant_id": "agg-01-delegator-2026",
  "grant_version": 1,
  "issuer_key_id": "<authority kid>",
  "max_hop_limit": 0,
  "max_permissions": ["order.create", "stock.read"],
  "max_tenant": null,
  "max_ttl_seconds": 60,
  "network_id": "gemvc-mesh-lab",
  "not_after": "2026-12-14T00:00:00Z",
  "not_before": "2026-12-13T00:00:00Z",
  "subject_credential_id": "<credential id>",
  "subject_instance_id": "aggregator-01",
  "subject_public_key_id": "<member kid>",
  "subject_service_id": "aggregator",
  "trusted_user_issuers": ["https://auth.example.example"]
}
```

`alg` is RS256. `kid` is the **issuer** key id. Structural header match is not cryptographic verification (`Signature` PHPDoc).

Grant **revocation** payload (also issuer-signed `SignedDocument`, not membership `RevocationRecord`):

```json
{
  "effective_at": "2026-12-13T22:00:00Z",
  "grant_id": "agg-01-delegator-2026",
  "kind": "delegator_grant_revoke",
  "serial": "dgr-1",
  "subject_credential_id": "<credential id>"
}
```

Do **not** send this through Mesh Sync `ChangeKind::Revoke` as implemented today (`EventApplier::revoke` feeds membership `RevocationSink`). First implementation: operator-provisioned grant + revoke files (same pattern as `issuer.pem`). Optional later sync of grant documents needs a **new** change kind or a payload discriminator; adding an enum case to `ChangeKind` is a breaking match change — out of this bump.

User sessions are **not** grant revokes.

### 6.3 User Delegation Statement

Compact RS256 JWS (RFC 7515 three-segment), same construction as `WorkloadProof` (`BASE64URL(header).BASE64URL(payload).BASE64URL(signature)`). Header `{"alg":"RS256","kid":"<subject_public_key_id>"}`. Signed by the **member** private key. This is not RFC 8693.

```php
namespace Gemvc\Mesh\Contracts\Delegation;

final class UserDelegationStatement
{
    public const SCHEME = 'gemvc-user-delegation-rs256';

    public const DEFAULT_TTL_SECONDS = 60;
}
```

```php
final readonly class UserDelegationClaims
{
    /**
     * @param list<string> $scope
     */
    public function __construct(
        public string $grantId,
        public string $networkId,
        public string $actorCredentialId,
        public string $actorServiceId,
        public string $actorInstanceId,
        public string $userId,
        public string $userIssuer,
        public ?string $userAudience,
        public string $destinationServiceId,
        public string $apiService,
        public string $apiMethod,
        public array $scope,
        public ?string $tenant,
        public int $issuedAt,
        public int $expiresAt,
        public string $tokenId,
        public string $requestBinding,
        public int $hopLimit,
        public int $sourceUserExpiresAt,
    ) {
    }
}
```

JWS payload members (alphabetical in documentation; encoder must emit a **stable** JSON object; verifiers decode JSON objects, not rely on key order):

| JSON | Claim | Rule |
|---|---|---|
| `acr` | actor credential id | = grant `subject_credential_id` = workload `sub` |
| `act` | actor service id | = grant `subject_service_id` = workload `svc` |
| `ain` | actor instance id | = grant `subject_instance_id` = workload `ins` |
| `aud` | destination service id | single Mesh `ServiceId`; must be in grant allowlist |
| `bnd` | request binding | **exact** CanonicalBinding string used in the workload proof |
| `exp` | statement expiry (unix) | see lifetime |
| `gid` | grant id | |
| `hlm` | hop limit | **must be 0** |
| `iat` | issued at | |
| `jti` | statement id | distinct from workload `jti` |
| `net` | network id | = grant and workload |
| `op` | `"ApiService.apiMethod"` | in grant `allowed_operations` |
| `scp` | string array | subset of grant `max_permissions`; non-empty; no `*` |
| `sub` | user id | `VerifiedUserContext::$userId` grammar |
| `sue` | source user exp (unix) | from UserAuthenticator; statement `exp` ≤ `sue` |
| `uis` | user issuer | must be in grant `trusted_user_issuers` |
| `uat` | user token audience | optional; see §6.8 |
| `ten` | tenant | optional; null omitted; cannot exceed grant |

Forbidden in the payload: access token, refresh token, password, `TOKEN_SECRET`, member private key, display names, emails.

Wire header (proposed): `X-Gemvc-User-Delegation` = compact JWS. Scheme on `UnverifiedMaterial` is `UserDelegationStatement::SCHEME`.

Grant on the hop (proposed): `X-Gemvc-Delegator-Grant` = base64url(`grant payload JSON`) + existing detached JWS in `X-Gemvc-Delegator-Grant-Signature`, **or** one header carrying `SignedDocument` JSON. Implementation must not put grant JSON inside the workload proof.

### 6.4 Canonical signing rules

| Document | Signed octets | Key | Verifier |
|---|---|---|---|
| Membership | membership JSON | issuer | existing |
| Delegator Grant | grant JSON in §6.2 | **issuer** | `SignatureVerifier` + configured `TrustAnchor` (same as membership issuer unless owner later splits keys) |
| Grant revoke | revoke JSON | **issuer** | same |
| Workload proof | compact JWS payload | **member** | `Rs256WorkloadAuthenticator` |
| User delegation | compact JWS payload | **member** named in grant `subject_public_key_id` | new verifier |
| HTTP response statement | existing | member | existing |

No new algorithms. Header `alg` cannot select HMAC/Ed25519.

### 6.5 Binding profiles

`CanonicalBinding::digest` is unchanged (`v2|{domain}|{sha256}`).

**Profile W — workload-only (preserve bytes exactly)**

- Domain: `http` (`HttpRequestBinding::DOMAIN` today).
- Fields in order: method, destination service id, path, query-pair count, sorted query pairs, payload SHA-256, `contentType()`, content encoding or `''`, schema ref or `''`.
- Identical to mesh-http 0.2.0 `HttpRequestBinding::digest`.
- Workload proof `bnd` is this string.
- Delegation headers **must be absent**. If present → `AuthenticationFailed`.

**Profile D — delegated (distinguishable)**

- Domain: `http-delegation` (valid `CanonicalBinding` domain: `^[a-z][a-z0-9-]{0,15}$`).
- Fields: **all nine Profile W fields in the same order**, then:
  - SHA-256 hex of the **grant payload JSON** (the signed octets, not the JWS).
  - SHA-256 hex of the **delegation JWS signing input payload JSON** (decoded payload bytes).
- Workload proof `bnd` **and** statement `bnd` **must equal** this Profile D string.
- Both grant and delegation headers **required**.

**Downgrade / substitution**

| Attack | Result |
|---|---|
| User/user_and_workload endpoint + Profile W | Deny / missing statement |
| Profile D digest + missing delegation header | Fail closed |
| Profile W digest + delegation headers | Fail closed (profile mismatch) |
| Swap statement, keep grant | Field digest 11 mismatch vs `bnd` |
| Swap grant | Field digest 10 mismatch |
| Copy statement to another path/body | `bnd` ≠ computed Profile D |
| Use statement `aud` Inventory on Sales path | `op`/`aud` vs route fail |

Do not add an empty 10th field on Profile W. That would change every existing `bnd`.

Do not use domain `http` with extra fields: a buggy peer might accept a 9-field prefix. Distinct domain makes `v2|http-delegation|…` unequal to any `v2|http|…`.

### 6.6 Verification sequence (destination)

Independent of Aggregator. No Auth callback.

```text
1. Resolve HttpEndpoint from path+method. Unknown → RouteNotRegisteredException.
2. Classify:
   a. no grant header AND no delegation header → Profile W
   b. both present → Profile D
   c. exactly one present → AuthenticationFailed
3. Compute binding for that profile from local method, local service id, path, query, payload.
4. WorkloadAuthenticator.authenticate(proof, WorkloadAuthenticationContext{
     expectedNetwork, audience, destinationService: local, now, requestBinding: computed
   })
   → VerifiedWorkloadContext  (existing)
5. If Profile W:
     PermissionEvaluator.evaluate(workload, policy)
     User/user_and_workload → Deny (unchanged for non-delegated)
     return VerifiedInboundCall without user
6. If Profile D:
     a. SignatureVerifier.verify(grant SignedDocument, issuer TrustAnchor)
     b. Parse DelegatorGrant; grant.networkId, subject* match VerifiedWorkloadContext
        and membership publicKeyId; grant covers now; maxHopLimit=0
     c. GrantRevocationSource.observe(grant) must be verified absence or non-applicable;
        Effective revoke, stale, unavailable → fail closed (same spirit as TrustPolicy)
     d. Verify compact delegation JWS with grant.subjectPublicKeyId RSA public key (from
        local membership directory — same source as workload auth). Reject if kid ≠ grant.
     e. Compare claims to grant, workload, computed binding, hopLimit=0, exp clocks
     f. Build:
          user = new VerifiedUserContext(sub, uis, roles: scp, audience: uat)
          delegated = new DelegatedUserContext(user, workload)
          extra = new VerifiedUserDelegation(delegated, grantId, tenant, exp, jti, sourceUserExp)
     g. PermissionEvaluator.evaluate(delegated, policy)
     h. ReplayGuard.accept(delegation jti) in a **distinct nonce namespace** from workload jti
7. Application resource ownership uses VerifiedUserDelegation, never headers.
```

A valid step-4 workload proof **stops**. Steps 6a–6g are mandatory for user identity.

### 6.7 Authorization decision matrix

Existing `PermissionEvaluator` signature reused. New class in mesh-http (e.g. `MeshPermissionEvaluator`) replaces `WorkloadPermissionEvaluator` for nodes that accept user endpoints. Workload-only nodes may keep the old evaluator.

| Policy | Subject | Extra | Decision |
|---|---|---|---|
| Public | `VerifiedWorkloadContext` Profile W | — | Allow (Mesh hop still authenticated) |
| Public | `DelegatedUserContext` Profile D | — | Allow |
| Public | user-only without workload | — | Impossible on Mesh inbound (proof required) |
| Workload | `VerifiedWorkloadContext` | — | Allow |
| Workload | `DelegatedUserContext` | — | Deny (user context is not a substitute for a workload-only op) |
| User | `DelegatedUserContext` | `scp` ⊇ every policy permission | Allow |
| User | `DelegatedUserContext` | missing permission | Deny |
| User | `VerifiedWorkloadContext` | — | Deny |
| UserAndWorkload | `DelegatedUserContext` | scope ok | Allow (workload already verified) |
| UserAndWorkload | `VerifiedWorkloadContext` only | — | Deny |
| any | unverified headers | — | Not a subject |

Ingress Aggregator uses `UserAuthenticator` + the same policy enum against `VerifiedUserContext` **before** minting a statement. Registry metadata is **not** the internet allowlist.

**Expansion forbidden:** `scp` must be subset of grant `max_permissions` **and** subset of permissions the ingress authenticator attributed to the user (adapter maps GEMVC `role` → permission names). Tenant cannot be set if grant `max_tenant` is null; cannot change if grant has a value.

### 6.8 Lifetime, user issuer, audience, tenant, source token

```
statement.exp = min(
  now + min(configuredTtl, grant.maxTtlSeconds, DEFAULT 60),
  grant.notAfter,
  membership.notAfter,
  sourceUserExpiresAt
)
```

Reject if that min ≤ now. Configurable TTL cannot exceed `DelegatorGrant::ABSOLUTE_MAX_TTL_SECONDS` (300) even if a grant says higher (grant constructor already caps).

**UserAuthenticator (ingress, not Mesh hop):**

```php
final readonly class UserAuthenticationPolicy
{
    /**
     * @param list<string> $acceptedIssuers
     * @param list<string> $acceptedAudiences  empty forbidden unless $allowMissingAudience
     */
    public function __construct(
        public array $acceptedIssuers,
        public array $acceptedAudiences,
        public bool $allowMissingAudience,
        public int $maxClockSkewSeconds = 60,
    ) {
    }
}
```

Default `allowMissingAudience = false`. Library **5.22.5** optional `TOKEN_AUDIENCE` mints and verifies `aud`. When it is unset, native GEMVC tokens remain 5.22.4-compatible and fail the adapter **strict** profile. `gemvc/mesh-auth-gemvc` 0.1.0 default is strict. The explicit `legacyMissingAudience(..., authorizeLegacyMissingAudience: true)` profile is the only way to accept tokens without `aud`, with a dedicated verifier and issuer list. Recommended Mesh production: `TOKEN_AUDIENCE` set and the strict profile. Opaque tokens: introspection; `exp` from introspection becomes `sourceUserExpiresAt`; cache ≤ that exp. Aggregator 0.1.0 is optional ingress.

`VerifiedUserContext::$audience` = token aud or null only in the explicit policy above.

### 6.9 Interfaces (contracts 0.4.1 additive)

```php
namespace Gemvc\Mesh\Contracts\Delegation;

use Gemvc\Mesh\Contracts\Identity\TrustAnchor;
use Gemvc\Mesh\Contracts\Security\DelegatedUserContext;
use Gemvc\Mesh\Contracts\Security\SignedDocument;
use Gemvc\Mesh\Contracts\Security\UnverifiedMaterial;
use Gemvc\Mesh\Contracts\Security\VerifiedUserContext;
use Gemvc\Mesh\Contracts\Security\VerifiedWorkloadContext;
use Gemvc\Mesh\Contracts\Support\UtcTimestamp;

interface DelegatorGrantVerifier
{
    public function verify(
        SignedDocument $presented,
        TrustAnchor $issuer,
        VerifiedWorkloadContext $actor,
        UtcTimestamp $now,
    ): DelegatorGrant;
}

interface GrantRevocationSource
{
    public function isRevoked(DelegatorGrant $grant, UtcTimestamp $now): bool;
}

interface UserDelegationIssuer
{
    public function issue(
        DelegatorGrant $grant,
        VerifiedUserContext $user,
        VerifiedWorkloadContext $actor,
        string $destinationServiceId,
        string $apiService,
        string $apiMethod,
        string $requestBinding,
        int $ttlSeconds,
        int $sourceUserExpiresAt,
        ?string $tenant,
    ): UnverifiedMaterial;
}

interface UserDelegationVerifier
{
    public function verify(
        UnverifiedMaterial $presented,
        DelegatorGrant $grant,
        VerifiedWorkloadContext $actor,
        string $expectedBinding,
        string $expectedDestinationServiceId,
        string $expectedApiService,
        string $expectedApiMethod,
        UtcTimestamp $now,
    ): VerifiedUserDelegation;
}

final readonly class VerifiedUserDelegation
{
    public function __construct(
        public DelegatedUserContext $delegated,
        public string $grantId,
        public ?string $tenant,
        public int $expiresAt,
        public string $tokenId,
        public int $sourceUserExpiresAt,
    ) {
    }
}
```

`UserDelegationIssuer` refuses if the actor credential is not the grant subject, if hop would be >0, if tenant/scope/destination/operation violate the grant, or if `ttl` would outlive `sourceUserExpiresAt`.

Implementations live in **mesh-identity**. mesh-http only encodes headers and chooses Profile W vs D. mesh-identity still has no HTTP dependency.

### 6.10 Confidentiality

Default for Profile D: **HTTPS required**. Proposed additive `TransportPolicy` flag `requireHttpsForDelegation` default **true** (http 0.2.1). Invoker refuses `http://` when emitting delegation headers. Inbound refuses Profile D on non-TLS SAPIs when the flag is true.

Profile W: existing `allowPlainHttp` unchanged.

Original Bearer never placed on Mesh hops.

### 6.11 Compromised authorized delegator

If the member private key **and** a still-valid grant exist, the attacker can mint statements for any `sub` whose `uis` is in `trusted_user_issuers`, within grant destination/operation/permission/tenant caps, until `min(statement TTL, grant.not_after)`.

They **cannot** be stopped by “check the workload signature” alone — that signature is valid.

Mitigations (all required in ops docs):

- Narrow grant allowlists.
- 60s statements.
- Issuer **grant revoke** + membership **credential revoke** (existing Sync path for membership).
- Member key rotation ⇒ new grant (old grant `subject_public_key_id` fails).
- Destinations fail closed on stale grant-revocation observations.
- Ingress allowlist limits which internet operations exist.

Blast radius is **that credential’s grant**, not the whole mesh and not other Aggregators’ keys.

### 6.12 Composer compatibility matrix

Caret as Composer implements for 0.x:

| Constraint in published composer.json | Allows | Rejects |
|---|---|---|
| identity 0.1.3, http 0.2.1, aggregator 0.1.0: `gemvc/mesh-contracts` `^0.4.1` | 0.4.1 | **0.4.0** and **0.5.0** |
| registry 0.1.0, sync 0.1.0: `gemvc/mesh-contracts` `^0.4` | 0.4.0 and 0.4.1 | **0.5.0** |
| http 0.2.1, aggregator 0.1.0: `gemvc/mesh-identity` `^0.1.3` | 0.1.3 | **0.1.2** and **0.2.0** |
| registry 0.1.0, sync 0.1.0: `gemvc/mesh-identity` `^0.1.2` | 0.1.2 and 0.1.3 | **0.2.0** |
| registry/sync require-dev: `gemvc/mesh-http` `^0.2.0` | 0.2.0 and 0.2.1 | **0.3.0** |
| sync: `gemvc/mesh-registry` `^0.1` | 0.1.x | 0.2.0 |

The first table is the published closure. The next table is the design-time release plan. Where they disagree, the published `composer.json` wins.

| Package | Production source | composer.json require | Release |
|---|---|---|---|
| mesh-contracts | **Add** `src/Delegation/*` only | still PHP ≥8.2 | **0.4.1** |
| mesh-identity | **Add** grant/statement verify/issue | published `gemvc/mesh-contracts` `^0.4.1` (the plan said keep `^0.4`; that is not what shipped) | **0.1.3** |
| mesh-http | **Add** headers, Profile D, evaluator, HTTPS-on-delegation | published contracts `^0.4.1` and identity `^0.1.3` | **0.2.1** |
| mesh-registry | none required for delegation | still contracts `^0.4` and identity `^0.1.2` | **0.1.0** |
| mesh-sync | none required (do not overload Revoke) | still contracts `^0.4`, identity `^0.1.2`, registry `^0.1` | **0.1.0** |
| gemvc/library | no mesh dependency | none | published **5.22.5** (this row originally said stay 5.22.4) |

Nodes that pin exact `0.4.0` must move to `0.4.1` when they want delegation types. Composer can still install contracts `0.4.0`, identity `0.1.2`, and http `0.2.0` for a registry or sync project that does not also require identity `0.1.3`, http `0.2.1`, or aggregator `0.1.0`. S5 installed that set and the Registry and Sync suites passed. The same suites also passed on 0.4.1+0.1.2 (HTTP stayed 0.2.0) and on 0.4.1+0.1.3 (HTTP 0.2.1). Passing those unit suites does not mean every older combination is compatible, and it does not mean HTTP 0.2.1 can select 0.4.0 or 0.1.2. Constraints were not raised. No later patch such as contracts 0.4.2 is published by this paragraph.

**Do not** publish 0.5.0/0.2.0/0.3.0 for this feature: every operational package would need a **metadata** require bump even with zero registry/sync source changes.

If a future change **mutates** existing constructors (`DelegatedUserContext`, `NodeCapability`, `ChangeKind`, Profile W field list), that is a real major-in-0.x jump with an explicit migration. This design avoids it.

### 6.13 Implementation and release sequence (after this design is approved)

1. contracts **0.4.1** — DTOs/interfaces + WIRE appendix. No behavior in dependents until they upgrade.
2. identity **0.1.3** — grant/statement RS256; tests for member-signed grant rejection.
3. http **0.2.1** — Profile D, headers, evaluator, `VerifiedInboundCall` + `?VerifiedUserDelegation`, HTTPS flag.
4. GEMVC JWT `UserAuthenticator` adapter in aggregator (later) using `UserAuthenticationPolicy`.
5. Lab pins 0.4.1/0.1.3/0.2.1; positive/negative tests.
6. **Then** mesh-aggregator.

No tags in this phase. That sentence is the pre-release plan. The tags in the status header now exist. Do not retag them. This file does not publish a later patch such as library 5.22.6.

### 6.14 Mandatory tests

**Positive:** Profile W byte-identical `bnd` to 0.2.0 vectors; Profile D createOrder with valid grant+statement; two Aggregators different keys; `scp` exact policy match; HTTPS delegated hop.

**Negative:** member-signed grant; env-only grant; workload proof without statement on `user` policy; statement without grant; Profile W+delegation headers; Profile D+wrong domain `http`; swapped user; extra permission; extra tenant; `hlm=1`; `aud` other service; expired user `sue`; expired grant; revoked grant; revoked member; reused delegation `jti`; reused workload `jti` vs delegation `jti` collision namespace; `X-User-Id` ignored; Bearer forwarded (must not be copied by invoker); missing `aud` when `allowMissingAudience=false`; opaque token without introspection exp; grant stale revocation observation; destination not on allowlist; operation not on allowlist.

### 6.15 Remaining owner decisions

1. Accept **0.4.1 / 0.1.3 / 0.2.1** instead of 0.5.0 / 0.2.0 / 0.3.0.
2. Grant signed by **membership issuer** (recommended) vs a separate delegation-issuer `TrustAnchor`.
3. Grant-on-every-request (recommended for independent Aggregators) vs pre-provisioned grants only.
4. GEMVC-JWT ingress: forbid until tokens have `aud`, vs explicit `allowMissingAudience` (documented reduced assurance).
5. `requireHttpsForDelegation` default true (recommended).
6. Grant revoke distribution: files only in 0.1.3 vs later dedicated sync kind.
7. Permission mapping table from GEMVC `role` → Mesh permission ids (application-specific; not in contracts).

---

## 7. Phase 6A comparison (retained)

Option A (bearer forwarding) and Option B (RFC 8693) remain **rejected** for Mesh hops. Ingress may consume a bearer **once** via `UserAuthenticator`. See the 6A analysis in git history if needed; the operational choice is Option C + D2 as specified above.

---

## 8. What this revision does not do

No production code, no published composer.json edits, no tags, no Aggregator, no Fast Internal Trust, no user-session Mesh Sync, no new JWT library, no `NodeCapability` enum change, no Profile W byte change.

