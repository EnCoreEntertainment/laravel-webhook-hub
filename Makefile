COMPOSE ?= docker compose

.PHONY: up down clean restart logs ps build migrate seed test lint analyse demo help

help:
	@echo "Targets:"
	@echo "  up        Build and start the full stack (postgres, redis, mock-provider, init, app, horizon, scheduler)"
	@echo "  down      Stop the stack"
	@echo "  clean     Stop the stack and remove volumes"
	@echo "  logs      Follow application logs"
	@echo "  ps        Show container status"
	@echo "  migrate   Run migrations and seeders in a one-off init container"
	@echo "  seed      Re-run demo seeders"
	@echo "  test      Run the Pest test suite in the tools profile (real PostgreSQL + Redis)"
	@echo "  lint      Check code style with Laravel Pint"
	@echo "  analyse   Run Larastan/PHPStan (level 6)"
	@echo "  demo      Run the end-to-end demo"

up:
	$(COMPOSE) up -d --build

down:
	$(COMPOSE) down

clean:
	$(COMPOSE) down -v --remove-orphans

restart:
	$(COMPOSE) restart app horizon scheduler

logs:
	$(COMPOSE) logs -f app horizon scheduler mock-provider

ps:
	$(COMPOSE) ps

build:
	$(COMPOSE) build

migrate:
	$(COMPOSE) run --rm init

seed:
	$(COMPOSE) exec -T app php artisan db:seed --force

test:
	$(COMPOSE) --profile tools run --rm --build test

lint:
	$(COMPOSE) --profile tools run --rm --build test php vendor/bin/pint --test

analyse:
	$(COMPOSE) --profile tools run --rm --build test php vendor/bin/phpstan analyse --memory-limit=1G --no-progress

demo:
	bash scripts/demo.sh
