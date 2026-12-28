# Changelog

All notable changes to this project will be documented in this file.

The format is based on [Keep a Changelog](https://keepachangelog.com/en/1.1.0/),
and this project adheres to [Semantic Versioning](https://semver.org/spec/v2.0.0.html).

## [Unreleased]

## [2.1.1] - 2026-12-28

### Fixed
- `loyalty:birthday-bonus` no longer fails for customers who have no loyalty account yet

## [2.1.0] - 2026-12-28

Upgrading: run a migration (adds the nullable `loyalty_point_transaction.remaining_points` column). Existing rows need no backfill.

### Fixed
- An order can no longer complete with a loyalty discount when its points were spent by another checkout in the meantime
- The API redemption endpoints only accept carts, not placed orders
- Orders completed through the Sylius API now earn points and the first-order bonus
- Expiry only removes the points of an earn or bonus that are still unspent; each debit now uses up the credits expiring soonest
- Points revoked for a cancelled order are no longer expired a second time, and already expired points are not revoked
- A refunded order has its earned points and bonus revoked, like a cancelled one; an order with another paid payment is left alone
- Restored points no longer count toward lifetime points, and revoking an order's points lowers lifetime points and can lower the tier

### Added
- `sylius_loyalty.tier_upgraded` event, dispatched when an account moves to a higher tier

## [2.0.0] - 2026-03-26

### Added
- Points earning on orders with tier-based multipliers
- Checkout redemption widget (Stimulus) with live discount updates
- Point expiry via `loyalty:expire-points` CLI command
- Birthday bonus via `loyalty:birthday-bonus` CLI command
- Registration, first-order, and birthday bonus events
- Tier system with earning multipliers (promote only, never demote)
- Admin panel for accounts, transactions, manual adjustments, and configuration
- Customer loyalty account page with transaction history
- REST API for redemption and account access
- DB-driven configuration editable from admin UI
- Workflow listeners for cancel/refund point restoration
- `LoyaltyOrderTrait` for extending the host app Order entity
- `Deduct` transaction type for negative adjustments
- Stimulus controller auto-discovery via `assets/package.json`
- GitHub Actions CI with PHPUnit and PHPStan (level 5)

[Unreleased]: https://github.com/abderrahimghazali/sylius-loyalty-plugin/compare/v2.0.0...HEAD
[2.0.0]: https://github.com/abderrahimghazali/sylius-loyalty-plugin/releases/tag/v2.0.0
