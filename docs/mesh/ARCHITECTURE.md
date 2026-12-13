# Operational mesh identity

Owner decision, 13 December 2026. The versioned copy ships in `gemvc/mesh-identity` as `docs/ARCHITECTURE.md`.

Mesh Identity is the transport-independent security foundation of GEMVC Mesh.

## Dependencies

Every operational GEMVC Mesh package depends on both `gemvc/mesh-contracts` and `gemvc/mesh-identity`.

This applies to `mesh-http`, `mesh-registry`, `mesh-aggregator`, `mesh-sync`, `mesh-rabbitmq`, `mesh-kafka`, network-facing mesh-docs functionality, and later operational packages.

`gemvc/mesh-contracts` stays independent of `gemvc/mesh-identity`. Do not add a dependency cycle. A pure contract consumer, an offline tool, or a static documentation generator is exempt when it does not take part in operational network communication. A central identity lookup is not required on every call.

## Duties of an operational package

An operational package reuses the shared identity and trust model. It authenticates participating workloads, validates membership and the authorized capabilities that apply, and enforces the signature, revocation, and replay checks that apply to that call. Failed verification fails closed. Workload identity stays independent of the transport. The package uses the authentication binding that fits that transport. Business authorization stays separate from workload authentication.

An operational package does not add a second identity system or an unauthenticated bypass.

## Limits

In-memory replay protection covers one PHP process. Distributed replay storage is a later adapter. Identity does not replace TLS. Workload authentication does not replace endpoint authorization or business authorization. Transport-specific bindings belong in the operational package that speaks that transport.

`gemvc/mesh-contracts` 0.4.0 is the shared payload and manifest version. `gemvc/mesh-identity` 0.1.2 requires `^0.4`. Application bytes are `ApplicationPayload`. Identity compares an opaque workload binding and does not interpret HTTP or broker fields. Version 1 HTTP bindings stay valid and do not cover content metadata. A request proof does not authenticate the HTTP response. A payload statement plus a current membership check does not prove authorization at publication time. Both `http` and `https` are production base URLs. Plain HTTP does not provide confidentiality or TLS server authentication, and a private network address is not identity.
