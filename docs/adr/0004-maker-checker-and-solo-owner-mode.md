# ADR-0004: Maker-Checker (`requester_id != approver_id`) & Solo-Owner Mode

- **Status:** Accepted (Enforced in Policy & `approval_requests`)
- **Context:** Small Bali villas often have a single Owner who performs all roles, while larger hotels require strict segregation of duties.
- **Decision:** Standard rule requires `requester_id != approver_id` for discounts above threshold, reversals/credit notes, and refunds above threshold. When `tenants.solo_owner_mode = true` (single Owner tenant), the Owner may both request and self-approve with a **mandatory non-empty reason** permanently flagged in `audit_logs`.
