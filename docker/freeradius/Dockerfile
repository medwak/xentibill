FROM debian:bookworm-slim

RUN apt-get update \
 && apt-get install -y --no-install-recommends freeradius freeradius-postgresql freeradius-utils \
 && rm -rf /var/lib/apt/lists/*

ENV RADDB=/etc/freeradius/3.0

COPY sql ${RADDB}/mods-available/sql
COPY queries.conf ${RADDB}/mods-config/sql/main/postgresql/queries.conf
COPY xentibill-site ${RADDB}/sites-available/xentibill
COPY xentibill-dynamic-clients ${RADDB}/sites-available/xentibill-dynamic-clients

RUN set -eux; \
    ln -sf ../mods-available/sql ${RADDB}/mods-enabled/sql; \
    rm -f ${RADDB}/mods-enabled/eap ${RADDB}/sites-enabled/default ${RADDB}/sites-enabled/inner-tunnel; \
    ln -sf ../sites-available/xentibill ${RADDB}/sites-enabled/xentibill; \
    ln -sf ../sites-available/xentibill-dynamic-clients ${RADDB}/sites-enabled/xentibill-dynamic-clients; \
    # no built-in localhost client with a well-known secret
    echo '# Clients come from the radius_nas view (see mods-available/sql)' > ${RADDB}/clients.conf; \
    chown -R freerad:freerad ${RADDB}

EXPOSE 1812/udp 1813/udp
# -f foreground, -l stdout logging. Use -X for full debug output.
CMD ["freeradius", "-f", "-l", "stdout"]
