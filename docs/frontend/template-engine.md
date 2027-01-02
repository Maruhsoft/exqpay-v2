# Exqpay single-source frontend template engine

## Runtime contract

The public landing page, customer portal, administrator portal, authentication pages and compliance pages are thin HTML mount points. Each declares one `data-exq-view` value and loads only `/assets/js/exq-ui.js`.

The central engine exposes a declarative component composer (stack, grid, card, text, link, badge, field, button and divider) plus shared field, card, row, notice, badge and icon primitives. Page trees describe content and ordering; the engine applies the common visual system. The central engine owns:
- Design tokens: colour, typography, spacing, radii, content width, navigation rail and control dimensions.
- Global shell: top bar, navigation, responsive sidebar, content area and page header.
- Layout primitives: grid, stack, card, row, field, action group, notice, badge and empty state.
- Responsive breakpoints and interaction states.
- Page composition and feature behaviour for public, customer and administrator surfaces.

No page should add its own CSS, inline style rules, layout dimensions or duplicate component styling. Components receive semantic content and options; the engine decides their placement, sizing, spacing, appearance, focus states and responsive behaviour. A central SVG icon registry keeps navigation and toolbar symbols consistent.

## View registry

| Mount value | Surface |
| --- | --- |
| `public` | Public landing |
| `customer-auth` | Google-only customer sign-in |
| `admin-auth` | Local administrator credentials and mandatory MFA |
| `customer` | Customer portal |
| `admin` | Administrator portal |
| `customer-compliance` | KYC, bank accounts and withdrawals |
| `admin-compliance` | KYC review, beneficiary controls and withdrawal review |

A new page should be a new view composition inside the engine, not a new stylesheet or component-specific CSS file. Use existing primitives and semantic variants. Extend the token catalogue only when a design decision must be shared across multiple surfaces.

## Design rules

1. Use the central grid and stack primitives for all placement. Do not add page-local margins, widths, gaps or arbitrary pixel dimensions.
2. Use semantic component variants (primary, secondary, danger, success, warning) rather than custom colours.
3. Keep content widths, card padding, field heights and navigation dimensions token-driven.
4. Components must remain content-focused. They do not own their own layout or visual identity.
5. All text from APIs is inserted as text, not interpreted as HTML.
6. Forms must preserve native labels, required fields, keyboard navigation, status announcements and visible focus states.
7. Responsive behaviour is defined centrally; pages do not implement their own breakpoints.
8. Keep customer and administrator navigation distinct while reusing the same shell and component catalogue.

## Current workflows

The central engine includes customer KYC submission/resubmission, private document upload, bank-account addition and status display, eligible-beneficiary selection, withdrawal requests/history, administrator KYC review and document access, bank ownership verification and whitelist/block/revoke actions, and withdrawal approval/rejection/manual payout settlement.

Administrator document access and sensitive compliance/financial decisions still require fresh MFA. The backend remains authoritative for KYC, whitelist, permissions, balances and ledger transitions; UI state is never an authorization control.

## Adding components and views

- Add a semantic primitive to the engine once.
- Define its default structure and variants in the shared token-driven stylesheet.
- Compose it into the required view using the existing grid/stack/card primitives.
- Add keyboard, mobile, empty, loading, error and success behaviour centrally.
- Add a CI syntax check and browser coverage for the affected workflow.
- Do not restore page-specific CSS or JS bundles.

The engine is intentionally a single frontend source file so the same component definitions and design rules govern every page and portal.
