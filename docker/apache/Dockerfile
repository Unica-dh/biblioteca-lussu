FROM httpd:2.4

# Abilita i moduli richiesti da Omeka e PHP-FPM
RUN apt-get update && apt-get install -y vim && \
    sed -i '/LoadModule rewrite_module/s/^#//g' /usr/local/apache2/conf/httpd.conf && \
    sed -i '/LoadModule proxy_module/s/^#//g' /usr/local/apache2/conf/httpd.conf && \
    sed -i '/LoadModule proxy_fcgi_module/s/^#//g' /usr/local/apache2/conf/httpd.conf && \
    sed -i '/LoadModule headers_module/s/^#//g' /usr/local/apache2/conf/httpd.conf

# Copia il nostro vhost
COPY ./docker/apache/vhost.conf /usr/local/apache2/conf/vhost.conf

# Includilo esplicitamente
RUN echo "Include /usr/local/apache2/conf/vhost.conf" >> /usr/local/apache2/conf/httpd.conf