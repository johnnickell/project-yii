FROM nginx:1.30.6-alpine

# Let the server block pass CONTENT_TYPE only when present; the stock include emits an empty header for GET.
RUN grep -vE '^fastcgi_param[[:space:]]+CONTENT_TYPE[[:space:]]' /etc/nginx/fastcgi_params \
    > /etc/nginx/fastcgi_params.tmp \
    && mv /etc/nginx/fastcgi_params.tmp /etc/nginx/fastcgi_params

COPY etc/docker/nginx/default.conf /etc/nginx/conf.d/default.conf
