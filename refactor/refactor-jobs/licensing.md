# Clarify licensing for the combined plugin

Deferred for discussion with Vipps MobilePay and Everyday AS after Christmas 2026. The preferred outcome is one MIT license for the plugin's own code, subject to confirmation that the rights cover Payment, Recurring and shared code. Leave existing notices in place pending that discussion.

## What the repository shows

- Commit `a5443655` on 28 May 2020 changed Payment from AGPLv3 to MIT. [CONTRIBUTING.md](../../CONTRIBUTING.md#license) records the change at version 1.4.8.
- During the September 2024 integration, Payment's MIT text moved to [payment/LICENSE](../../payment/LICENSE). The merge at `1c884d8c` brought in Recurring's AGPLv3 text at the root. By `bf2e5db1`, [LICENSE](../../LICENSE) and [recurring/LICENSE](../../recurring/LICENSE) contained identical copies.
- [woo-vipps.php](../../woo-vipps.php) and [readme.txt](../../readme.txt) declare MIT. Recurring's [Composer manifest](../../recurring/composer.json) declares AGPL-3.0-or-later and its [npm manifest](../../recurring/package.json) declares ISC.
- The [Recurring README](../../recurring/README.md) names Vipps MobilePay as owner and Everyday AS as maintainer. Confirm the scope of those rights, including contributions made before and after the merge.

## Questions for the next meeting

1. Did the original request to adopt MIT also cover Recurring? Can we locate the written decision or agreement?
2. Who can authorize MIT distribution of the combined code? Are any contributor permissions or third-party notices outstanding?
3. If MIT cannot cover all components, what terms and notices should accompany the combined release?

## After the decision

Record the agreed scope and supporting approvals. If authorized, consolidate the plugin's own license text at the root, preserving copyright notices. Retain any separately required notices. Align the plugin header, readmes, contribution guide and package metadata with the agreed terms. Check the release archive as well as the source tree.
