# List available recipes
default:
    @just --list

# Install dependencies
install:
    composer install

# Update dependencies
update:
    composer update

# Fix code style
lint:
    vendor/bin/ecs check --fix

# Check code style without fixing
lint-check:
    vendor/bin/ecs check

# Run static analysis
analyse:
    composer phpstan

# Run tests
test:
    vendor/bin/pest

# Run tests with coverage
test-coverage:
    vendor/bin/pest --coverage

# Run all checks
check: lint-check analyse test

# Run the checks GitHub runs, with the installed dependencies
verify: test
