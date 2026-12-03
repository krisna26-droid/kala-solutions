# ADR-0006: Phase 1 Scope-Cut Priority If Schedule Slips

- **Status:** Accepted
- **Context:** Phase 1 is the heaviest phase (Vertical Slice Pilot).
- **Decision:** If Phase 1 timeline slips, defer in this exact order while keeping the pilot usable: (1) `M06` Executive Dashboard widgets, (2) Full multi-step approval workflow (keep reversal + solo-owner mode first). Never defer `TenantContext`, `room_nights` concurrency tests, or append-only folio integrity.
