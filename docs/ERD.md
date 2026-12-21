# Entities and workflows
```mermaid
erDiagram
  COMPANY ||--o{ MEMBERSHIP : scopes
  USER ||--o{ MEMBERSHIP : joins
  COMPANY ||--o{ PARTY : owns
  COMPANY ||--o{ ACCOUNT : owns
  COMPANY ||--o{ JOURNAL : scopes
  COMPANY ||--o{ SEQUENCE : owns
  COMPANY ||--o{ AUDIT_EVENT : records
  COMPANY ||--o{ IDEMPOTENCY_KEY : scopes
  PARTY ||--o{ OBLIGATION : owes_or_is_owed
  PARTY ||--o{ PAYMENT : pays_or_receives
  OBLIGATION ||--o{ DOCUMENT_LINE : contains
  PAYMENT ||--o{ ALLOCATION : funds
  OBLIGATION ||--o{ ALLOCATION : settles
  OBLIGATION ||--o{ CREDIT_NOTE : corrects
  JOURNAL ||--|{ JOURNAL_LINE : balances
  ACCOUNT ||--o{ JOURNAL_LINE : classifies
  JOURNAL o|--o| JOURNAL : reverses
```
Company identity/settings belong to COMPANY. Each business row has a company ID. Lines may carry party and source IDs for drilldown. Journal has immutable, uniquely indexed (company, source type, source ID, action) and (company, posting sequence) keys. Use company + business date + sequence for reporting, company + direction + party + due date for aging, and indexes on both allocation sides. Allocation and correction history uses append-only linked events; eligibility is derived as of cutoff.

```mermaid
flowchart LR
    D[Draft] -->|authorized post, lock and balance| P[Posted]
    D -->|discard| V[Voided with no posting]
    P -->|cash + eligible allocations| A[Unpaid / partial / paid derived]
    P -->|authorized correction with reason| R[Linked reversal or credit]
    A -->|excess cash| U[Advance]
    U -->|later authorized allocation| A
    U -->|authorized refund| F[Refund voucher]
```
