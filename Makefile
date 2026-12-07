.PHONY: up down logs reset up-65 up-66 up-67 up-68 down-65 down-66 down-67 down-68 logs-65 logs-66 logs-67 logs-68 test test-65 test-66 test-67 test-68 test-phpunit test-e2e build-admin zip

# First boot pulls the images and runs plugin install inside boot_end.sh, per container.
WAIT_TIMEOUT ?= 300

up:
	docker compose up -d --wait --wait-timeout $(WAIT_TIMEOUT)
	@echo ""
	@echo "Dropday Shopware demo is ready (admin / shopware on all four):"
	@echo "  Shopware 6.5 - Storefront: http://localhost:8065  Admin: http://localhost:8065/admin  Adminer: http://localhost:8865"
	@echo "  Shopware 6.6 - Storefront: http://localhost:8066  Admin: http://localhost:8066/admin  Adminer: http://localhost:8866"
	@echo "  Shopware 6.7 - Storefront: http://localhost:8067  Admin: http://localhost:8067/admin  Adminer: http://localhost:8867"
	@echo "  6.8 preview  - Storefront: http://localhost:8068  Admin: http://localhost:8068/admin  Adminer: http://localhost:8868  (6.7 + v6.8.0.0 feature flag)"
	@echo ""

down:
	docker compose down

logs:
	docker compose logs -f

reset:
	docker compose down -v
	$(MAKE) up

# Bring up / tear down / follow logs for a single Shopware version, e.g. `make up-67`.
up-65:
	docker compose up -d --wait --wait-timeout $(WAIT_TIMEOUT) shop-65
	@echo "Shopware 6.5 ready: http://localhost:8065  Admin: http://localhost:8065/admin"

up-66:
	docker compose up -d --wait --wait-timeout $(WAIT_TIMEOUT) shop-66
	@echo "Shopware 6.6 ready: http://localhost:8066  Admin: http://localhost:8066/admin"

up-67:
	docker compose up -d --wait --wait-timeout $(WAIT_TIMEOUT) shop-67
	@echo "Shopware 6.7 ready: http://localhost:8067  Admin: http://localhost:8067/admin"

down-65:
	docker compose stop shop-65

down-66:
	docker compose stop shop-66

down-67:
	docker compose stop shop-67

logs-65:
	docker compose logs -f shop-65

logs-66:
	docker compose logs -f shop-66

logs-67:
	docker compose logs -f shop-67

# Shopware 6.8 is not released yet: 6.7 with the v6.8.0.0 feature flag (see docker-compose.yml).
up-68:
	docker compose up -d --wait --wait-timeout $(WAIT_TIMEOUT) shop-68
	@echo "Shopware 6.8 preview ready: http://localhost:8068  Admin: http://localhost:8068/admin"

down-68:
	docker compose stop shop-68

logs-68:
	docker compose logs -f shop-68

# Tests run inside the containers against the working tree (see bin/run-tests.sh).
test:
	bin/run-tests.sh 65 66 67 68

test-65:
	bin/run-tests.sh 65

test-66:
	bin/run-tests.sh 66

test-67:
	bin/run-tests.sh 67

test-68:
	bin/run-tests.sh 68

test-phpunit:
	SUITE=phpunit bin/run-tests.sh 65 66 67 68

test-e2e:
	SUITE=e2e bin/run-tests.sh 65 66 67 68

# Rebuilds src/Resources/public/administration for Shopware 6.5/6.6 (webpack) and 6.7 (Vite).
build-admin:
	bin/build-admin.sh

# Builds dist/DropdayShopware.zip from the checked-out commit (see bin/build-zip.sh).
zip:
	bin/build-zip.sh
