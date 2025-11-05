FROM httpd:2.4

ARG APP_ENV=prod
ENV APP_ENV=${APP_ENV}

RUN apt-get update && apt-get install -y vim && \
    sed -i '/LoadModule rewrite_module/s/^#//g' /usr/local/apache2/conf/httpd.conf && \
    sed -i '/LoadModule proxy_module/s/^#//g' /usr/local/apache2/conf/httpd.conf && \
    sed -i '/LoadModule proxy_fcgi_module/s/^#//g' /usr/local/apache2/conf/httpd.conf && \
    sed -i '/LoadModule headers_module/s/^#//g' /usr/local/apache2/conf/httpd.conf

COPY ./docker/apache/vhost.conf /usr/local/apache2/conf/vhost.conf
RUN echo "Include /usr/local/apache2/conf/vhost.conf" >> /usr/local/apache2/conf/httpd.conf

CMD ["sh", "-c", "if [ \"$APP_ENV\" = \"local\" ]; then apachectl -D FOREGROUND -D LOCAL; else apachectl -D FOREGROUND -D PROD; fi"]
