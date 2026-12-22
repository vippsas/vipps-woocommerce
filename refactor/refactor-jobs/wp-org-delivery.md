# Review delivery to the WordPress.org SVN repository

Schedule this after the internal call review. Start by walking through an actual release with the maintainer, including any scripts or checkouts outside this repository. Establish how the Git revision, built assets, SVN changes and distributed plugin are related before choosing tooling.

## What a maintainer should be able to verify

- From a named Git revision, prepare a clean plugin directory and preview the exact files to add, change and remove in SVN. Account for renamed directories and stale generated files left by the refactor.
- Check the installed plugin includes the runtime assets for Payment, Shared and Recurring. Distinguish plugin files from WordPress.org listing assets in `wp-org-assets/` and development-only material.
- Compare the plugin header, readme stable tag, changelog and intended release tag. Payment and Recurring have their own version constants. Preserve their independent meanings.
- Review changes to trunk, release tags and listing assets separately. Keep preparation and inspection usable without publishing. Test the staged plugin on a clean install and as an upgrade before release.

Document the agreed commands, verification steps and recovery procedure. Rehearse against a local staging area before making any changes to WordPress.org.
