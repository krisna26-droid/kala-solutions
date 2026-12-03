# ADR-0003: Platform Admin Impersonation Is Read-Only by Default

- **Status:** Accepted (Enforced from Phase 1)
- **Context:** Unrestricted impersonation would allow bypassing all tenant RBAC and maker-checker controls.
- **Decision:** Platform Admin impersonation enters a strict **read-only mode** by default. All write endpoints touching money (folio, payments, refunds), maker-checker approvals, gateway configuration, and PII export are hard-blocked while `impersonator_id` is present in session, and every impersonation session is written to `audit_logs`.
