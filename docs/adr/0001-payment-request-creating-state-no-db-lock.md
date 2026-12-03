# ADR-0001: No DB Row Lock Held During External Xendit API Calls

- **Status:** Accepted (Pre-Phase 3b)
- **Context:** Holding a `SELECT ... FOR UPDATE` row lock on `payment_requests` while calling Xendit `POST /sessions` risks exhausting DB connections if Xendit is slow or times out.
- **Decision:** Acquire a brief DB lock solely to transition `payment_request` to `CREATING` and increment `attempt_no`, commit immediately, call Xendit outside the DB transaction using deterministic `reference_id = "{payment_request_uuid}-att-{attempt_no}"`, then persist the returned `payment_session_id`.
- **Recovery:** If the worker crashes mid-call, the periodic reconciliation job queries Xendit using the deterministic `reference_id` to recover orphaned sessions.
