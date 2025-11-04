FROM nginx:1.27

COPY ./docker/nginx/nginx.conf /etc/nginx/nginx.conf
COPY ./app /var/www/html/app

CMD ["nginx", "-g", "daemon off;"]