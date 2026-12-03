# Changelog

Nothing here is written by hand. The release workflow (`.github/workflows/release.yml`) writes each version's entry
from the commits it releases, as the notes of the repository's GitHub release of that version, next to its package and
`SHA256SUMS`: the releases are the changelog, 0.1.0 and 0.1.1 included. No version is written into the repository
either: a release's version is its tag (README.md, Releases).

## 0.0.0 (the working copy)

The host trial (`bin/host-trial.sh`) installs the working copy under the version of this heading: a working copy is
not a release.
