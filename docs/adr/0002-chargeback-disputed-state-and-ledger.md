# ADR-0002: Card Chargeback `DISPUTED` State & Phase 3b Verification

- **Status:** Accepted (Verify in Phase 3b Sandbox)
- **Context:** Card disputes incur USD 25 per dispute borne by the hotel and can reverse settled funds.
- **Decision:** Add `DISPUTED`, `DISPUTE_WON`, and `DISPUTE_LOST` states to the payment state machine, plus an append-only ledger entry when funds are clawed back.
- **Verification Gate (Phase 3b):** Confirm in Xendit docs/sandbox whether Xendit emits a chargeback/dispute webhook event and record its exact payload schema.
