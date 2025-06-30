FROM nginx:1.27

COPY ./docker/nginx/nginx.conf /etc/nginx/nginx.conf
COPY ./app /var/www/html/app

EXPOSE 80
CMD ["nginx", "-g", "daemon off;"]