FROM nginx:1.27

COPY ./docker/nginx/nginx.conf /etc/nginx/nginx.conf
COPY ./app /var/www/html/app

RUN curl -sS https://getcomposer.org/installer | php -- \
    --install-dir=/usr/local/bin --filename=composer \
&& composer --version

EXPOSE 80
CMD ["nginx", "-g", "daemon off;"]