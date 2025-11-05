# Biblioteca Emilio Lussu

## Initial configurations

cp .env.example .env

Impostare nel .env APP_ENV=local o APP_ENV=production

Verifica la correttezza delle informazioni nei file:
biblioteca-lussu/config/database.ini
biblioteca-lussu/config/local.config.php

## Getting started

docker compose build
docker compose up -d

## Composer update

docker exec bibliotecaemiliolussu_php-fpm composer update

potrebbe richiedere un token github