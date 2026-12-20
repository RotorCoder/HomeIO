# Samba Active Directory domain controller for HomeIO's identity stack (2026-12-20): the user directory Keycloak
# federates over LDAPS (deploy/keycloak). Debian stable's own Samba packages; rebuilt weekly by homeio-docker-update
# (policy 'patch', build mode) so it picks up Debian's security fixes.
FROM debian:trixie-slim
RUN apt-get update \
 && DEBIAN_FRONTEND=noninteractive apt-get install -y --no-install-recommends \
      samba samba-ad-dc samba-ad-provision samba-dsdb-modules samba-vfs-modules winbind ldb-tools tdb-tools ca-certificates tini \
 && apt-get clean && rm -rf /var/lib/apt/lists/*
COPY entrypoint.sh /usr/local/sbin/entrypoint.sh
RUN chmod 755 /usr/local/sbin/entrypoint.sh
HEALTHCHECK --interval=60s --timeout=10s --start-period=60s \
  CMD ldbsearch -H /var/lib/samba/private/sam.ldb -s base -b '' dnsHostName > /dev/null || exit 1
ENTRYPOINT ["/usr/bin/tini", "--", "/usr/local/sbin/entrypoint.sh"]
