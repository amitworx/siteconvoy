# SiteConvoy

> [!WARNING]
> **Pre-release / Not Production-Ready**  
> SiteConvoy is under early development. It can move a subsite to a standalone site with WP-CLI, but this is new and has only been tested on synthetic sites. Try it on copies, not on production sites.

SiteConvoy is an open-source, full-spectrum WordPress migration plugin focused on WordPress Multisite networks and standalone installations.

---

## Purpose and Scope

WordPress Multisite migrations are notoriously complex due to shared database tables, blog-specific table prefixes, path routing (subdomains vs. subdirectories), serialized configuration data, user ID mappings, and media structures.

SiteConvoy is being designed to provide reliable, verifiable, and transparent migration workflows covering all four core directions without artificial paywalls or arbitrary file-size limitations:

1. **Multisite Subsite &rarr; Standalone WordPress**: Extract an individual subsite into a self-contained, independent single-site WordPress install. This includes first-class support and careful handling for the network's **main site (Site ID 1)**.
2. **Multisite Subsite &rarr; Another Multisite Network**: Transfer a subsite from one network into an existing target network, handling table prefix rewrites, user collision reviews, and network-specific media locations.
3. **Full Multisite Network &rarr; New Environment / Domain**: Package and migrate an entire network (all sites, network options, shared users, and uploads) across domains, hosts, or server environments.
4. **Standalone WordPress &rarr; Multisite Subsite**: Import an independent standalone WordPress site into an existing multisite network as a new subsite.

---

## Open-Source Principles

- **True Open Source**: Licensed under GPL-2.0-or-later, matching WordPress core.
- **No Artificial Gating**: No vendor lock-in, commercial feature paywalls, or arbitrary migration size limits.
- **Security by Design**: Explicit preflight checks, cryptographic integrity verification, cautious identity resolution (no silent account merging), backup checkpoints, and strict permission verification.
- **Test-Driven Reliability**: Full reproducible verification using real multisite fixtures, automated test suites, staged operations with best-effort compensating rollback, and transparent failure reporting.

---

## Current Status & Documentation

- **Status**: Pre-release (Milestone M2, direction 1 of 4).
- **Working**: [Moving a subsite to a standalone site](docs/migrating-a-subsite.md) with WP-CLI, including backup and rollback.
- **Not built yet**: The other three directions and an admin screen.
- **Prerequisites & System Requirements**:
  - Declared and tested baseline (`siteconvoy.php` & `composer.json`): WordPress `>=6.7`, PHP `>=8.1`.
  - Automated CI & local test harness verified on: WordPress `6.7`, PHP `8.1`, `8.2`, `8.3` (GitHub Actions CI matrix) and local `@wordpress/env` (PHP `8.2`, MariaDB `11.8`).

For details on the project roadmap, local development environment, discovery/preflight contracts, architectural designs, research, and migration specifications, see:
- [Moving a Subsite to a Standalone Site](docs/migrating-a-subsite.md)
- [Migration Scope Planner & Table Selection Contracts](docs/planning-scope.md)
- [Read-Only Source Discovery & Preflight Contracts](docs/discovery-preflight.md)
- [Local Development & Test Environment Guide](docs/development-environment.md)
- [Roadmap](docs/roadmap.md)
- [Architecture & Subsystem Specification](docs/architecture.md)
- [Migration Matrix & Acceptance Criteria](docs/migration-matrix.md)
- [Testing Strategy & Synthetic Fixtures](docs/test-strategy.md)
- [Research: WordPress Core Data Inventory](docs/research/core-data-inventory.md)
- [Research: Migration Feasibility Analysis](docs/research/migration-feasibility.md)
- [Research: Security & Threat Model](docs/research/security-threat-model.md)
- [Research: Primary Sources Bibliography](docs/research/sources.md)

---

## Contributing

We welcome community collaboration, architectural feedback, and future code contributions! Please review our [Contributing Guidelines](CONTRIBUTING.md) and [Agent / Automation Guidelines](AGENTS.md) before submitting issues or pull requests.

Security disclosures should be reported according to our [Security Policy](SECURITY.md).

---

## License

SiteConvoy is free software licensed under the [GNU General Public License v2.0 or later (GPL-2.0-or-later)](LICENSE).
