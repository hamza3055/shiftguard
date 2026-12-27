FROM php:8.4-cli-alpine
WORKDIR /app
COPY api.php ShiftStore.php ./
RUN mkdir /data && chown www-data:www-data /data
ENV SHIFT_DB=/data/shifts.sqlite
USER www-data
EXPOSE 8080
CMD ["php", "-S", "0.0.0.0:8080", "api.php"]
