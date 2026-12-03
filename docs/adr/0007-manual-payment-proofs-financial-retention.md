# ADR-0007: `manual_payment_proofs` Under Financial Retention Policy

- **Status:** Accepted (Phase 3a)
- **Context:** Uploaded bank transfer receipts contain both financial proof and personal data (payer name, bank account).
- **Decision:** Classify `manual_payment_proofs` under **statutory financial retention** (same category as folios and invoices, NOT subject to post-checkout PII photo auto-purge). Encrypt at rest in S3/R2 with access logging.
