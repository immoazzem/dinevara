# Product

Dinevara is a restaurant operating system: an owner-customizable public site
(menu, reservations, customer accounts) in front of a full management backend
(POS/orders, kitchen display, inventory, reports), multi-tenant from day one.

## Users

- **Owner/manager** — menu, prices, staff, reports, site content (no code).
- **Cashier** — POS billing, split bills, bKash/Nagad/cash, receipts.
- **Waiter** — floor plan, table sessions, QR order approval.
- **Kitchen** — KDS tickets, prep states, stock-out flags.
- **Customer** — bilingual menu, QR ordering, reservations, loyalty.
- **Platform admin** — tenants, plans, support (SaaS mode).

## Bangladesh requirements

BDT (integer poisha), Asia/Dhaka business days (04:00 cut-off default),
Bengali default with English toggle, BD phone validation, bKash/Nagad/SSLCommerz,
VAT/service-charge snapshots on invoices, low-bandwidth tolerance.

## Non-goals (v1)

Native mobile apps, delivery-marketplace integrations, multi-currency,
event sourcing, microservices.
