# List available recipes
default:
    @just --list

# Install dependencies
install:
    composer install

# Update dependencies
update:
    composer update

# Run tests
test:
    vendor/bin/pest

# Run the checks GitHub runs, with the installed dependencies
verify:
    composer validate --no-check-publish
    composer audit
    vendor/bin/phpstan analyse --no-progress --memory-limit=512M
    vendor/bin/pest
