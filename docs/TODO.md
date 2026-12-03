# Kala Solutions — Pre-Coding & Parallel Validation TODO

## Engineering (Krisna — Phase 1 Execution Order)
- [ ] **Sprint 1A (Current):** Run `scripts/sprint1a-bootstrap.ps1`, verify Laravel 13 + Docker (`binlog_format=ROW`, Redis AOF, no public DB/Redis ports), `TenantContext`, Spatie Teams (`tenant_id`), `BlindIndexService` (HKDF), and green `TenantIsolationTest`.
- [ ] **Sprint 1B:** Implement `room_types`, `rooms`, `room_type_daily_inventory` (18-month pre-generation + delta lock), `daily_rates` (basic), `room_nights` (`READ COMMITTED` + retry 1213 + HTTP 409), and real parallel concurrency test suite.
- [ ] **Sprint 1C:** Implement append-only `folios` / `folio_entries` (`BIGINT` minor units + configurable PB1/service tax), manual Night Audit, and `cash_shifts`.
- [ ] **Sprint 1D:** Implement check-in/out, multi-guest (`reservation_guests` + encrypted ID + blind index), housekeeping, read-only calendar grid (`M07a`), `audit_logs`, and i18n keys (`id`).
- [ ] **Early Pilot Deploy:** Deploy Phase 1 Vertical Slice to `staging.kalasolutions.io` (Coolify) as soon as core cycle runs.

## Parallel Business & Process Validation (Frank Brueggemann)
- [ ] Confirm 1 real pilot property commitment.
- [ ] Finalize ownership/IP split, legal entity, and account registration owner (domain, VPS/S3, Xendit, Meta/WA BSP, Channex.io).
- [ ] Model SaaS subscription pricing vs per-tenant COGS (factoring hotel Xendit USD 50/mo minimum).
- [ ] Validate Flywire small-villa onboarding eligibility (gate before Phase 3b).
- [ ] Confirm APOA (Imigrasi) & CAKRAWASI (PHRI/Polda Bali) mandatory scope & import format (gate before Phase 2).
- [ ] Choose WhatsApp Meta Embedded Signup vs local BSP (gate before Phase 3b).
- [ ] Confirm statutory invoice retention period with Indonesian accountant & breach notification deadlines (UU PDP / GDPR) with legal counsel.
