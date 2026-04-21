.PHONY: up down build test migrate migrate-test cache-clear

up:
	docker compose up -d

down:
	docker compose down

build:
	docker compose build

test:
	docker compose exec -e APP_ENV=test -e APP_DEBUG=0 php vendor/bin/phpunit --testdox

cache-clear:
	docker compose exec php php bin/console cache:clear
	docker compose exec -e APP_ENV=test -e APP_DEBUG=0 php php bin/console cache:clear --env=test

migrate:
	docker compose exec php php bin/console doctrine:migrations:migrate --no-interaction

migrate-test:
	docker compose exec -e APP_ENV=test -e APP_DEBUG=0 php php bin/console doctrine:migrations:migrate --no-interaction --env=test
