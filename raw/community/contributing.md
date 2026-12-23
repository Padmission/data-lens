# Contributing

> How to contribute to Data Lens

Data Lens is open source and contributions are welcome — bug reports, feature suggestions, documentation improvements, and pull requests.

Full contribution guidelines, coding standards, and the test suite instructions live in [CONTRIBUTING.md](https://github.com/Padmission/data-lens/blob/4.x/.github/CONTRIBUTING.md) in the repository.

## Quick Start

```bash
git clone https://github.com/YOUR_USERNAME/data-lens.git
cd data-lens
composer install

composer test          # pint --test + rector --dry-run + pest
composer analyse        # phpstan
```

All pull requests must pass `composer test` and include tests for new behavior.
