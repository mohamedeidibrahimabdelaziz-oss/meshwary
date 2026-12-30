# Meshwary database foundation

This package contains the first PostgreSQL schema migration. It is designed for a new staging database only. It must not be applied to the legacy MySQL service or any production data until a reviewed migration and rollback exercise is completed.

## Apply in staging
1. Provision PostgreSQL only after confirming the hosting plan and cost.
2. Take and verify a backup before any schema operation.
3. Apply migrations/001_initial_schema.sql using a migration runner with a dedicated least-privilege migration role.
4. Verify table counts, constraints, indexes, and seed roles.
5. Keep application runtime credentials separate from migration credentials.

## Security rules
- National ID is stored only as authenticated ciphertext plus nonce/tag and a keyed HMAC lookup index. Keep encryption/HMAC keys outside PostgreSQL and rotate using pii_key_version.
- Never log national IDs, passwords, reset tokens, or raw uploaded file contents.
- A national ID alone is not sufficient for password recovery. Reset tokens must be random, short-lived, one-use, hashed at rest, rate limited, and sent only to a previously verified contact.
- Scope every data query by the active account role and its national/province/district/center scope.
- Enforce enrollment capacity inside a transaction with row locking or a conditional update; never rely on a separate count check.
- Keep document metadata and signer snapshots immutable after issuance.
- Publish background jobs through the transactional outbox; consumers must be idempotent.

## Current status
The migration is source-controlled but not applied. PostgreSQL is not provisioned or connected. The legacy MySQL database and its uploads remain untouched.
