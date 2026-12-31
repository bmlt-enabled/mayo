COMMIT := $(shell git rev-parse --short=8 HEAD)
ZIP_FILENAME := $(or $(ZIP_FILENAME), $(shell echo "$${PWD\#\#*/}.zip"))
BUILD_DIR := $(or $(BUILD_DIR),"build")
VENDOR_AUTOLOAD := vendor/autoload.php
BASENAME := $(shell basename $(PWD))
ZIP_FILE := build/$(BASENAME).zip

ifeq ($(PROD)x, x)
	COMPOSER_ARGS := --prefer-dist --no-progress
else
	COMPOSER_ARGS := --no-dev
endif

.PHONY: help
help:  ## Print the help documentation
	@grep -E '^[a-zA-Z_-]+:.*?## .*$$' $(MAKEFILE_LIST) | sort | awk 'BEGIN {FS = ":.*?## "}; {printf "\033[36m%-30s\033[0m %s\n", $$1, $$2}'

$(ZIP_FILE): $(VENDOR_AUTOLOAD)
	npm ci
	npm run build
	$(MAKE) i18n
	git archive --format=zip --output=${ZIP_FILENAME} $(COMMIT)
	zip -r ${ZIP_FILENAME} vendor/ -x "*.neon" -x "*.toml" -x "*.stub" -x "*.bat" -x "**/carbon" -x "**/phpcs" -x "**/phpcbf"
	zip -r ${ZIP_FILENAME} assets/js/dist
	zip ${ZIP_FILENAME} languages/*.mo languages/mayo-events-manager-*-*.json
	mkdir ${BUILD_DIR} && mv ${ZIP_FILENAME} ${BUILD_DIR}/

.PHONY: build
build: $(ZIP_FILE)  ## Build the release zip file

.PHONY: clean
clean:  ## clean
	rm -rf build dist

$(VENDOR_AUTOLOAD):
	composer install $(COMPOSER_ARGS)

.PHONY: composer
composer: $(VENDOR_AUTOLOAD) ## Runs composer install

.PHONY: lint
lint: composer ## PHP Lint
	vendor/squizlabs/php_codesniffer/bin/phpcs *.php

.PHONY: fmt
fmt: composer ## PHP Fmt
	vendor/squizlabs/php_codesniffer/bin/phpcbf *.php

.PHONY: test
test: composer ## PHP Unit Test
	vendor/bin/phpunit

.PHONY: coverage
coverage: composer ## PHP Unit Test with Coverage
	XDEBUG_MODE=coverage vendor/bin/phpunit --coverage-clover coverage.xml

.PHONY: pot
pot: ## Regenerate languages/mayo-events-manager.pot from source
	php scripts/generate-pot.php > languages/mayo-events-manager.pot

.PHONY: pot-check
pot-check: ## Fail if the .pot is missing strings from source or has stale ones
	php scripts/generate-pot.php --check

.PHONY: translations
translations: ## Generate JSON translation files for JS bundles from .po files
	php scripts/generate-json-translations.php

# msgfmt when gettext is installed, otherwise the dependency-free PHP compiler
# (byte-identical to `msgfmt --no-hash`). Force the fallback with `make mo MSGFMT=`.
MSGFMT ?= $(shell command -v msgfmt 2>/dev/null)

.PHONY: mo
mo: ## Compile .po files to .mo (msgfmt, or scripts/compile-mo.php without gettext)
	@set -e; cd languages; \
	if [ -n "$(MSGFMT)" ]; then echo "Compiling .mo files with $(MSGFMT)"; \
	else echo "msgfmt not found; compiling .mo files with scripts/compile-mo.php"; fi; \
	for f in *.po; do \
		if [ -n "$(MSGFMT)" ]; then "$(MSGFMT)" --check "$$f" -o "$${f%.po}.mo"; \
		else php ../scripts/compile-mo.php "$$f" "$${f%.po}.mo"; fi; \
	done

.PHONY: i18n
i18n: translations mo ## Build all translation artifacts (.json + .mo) from .po files