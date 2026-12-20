#!/bin/bash
# First start: provision the domain (realm, NetBIOS name and Administrator password from the environment / secret file),
# with HomeIO's own TLS certificate for LDAPS and strong auth required. Later starts: just run Samba in the foreground.
set -euo pipefail
REALM=${SAMBA_REALM:?}
DOMAIN=${SAMBA_DOMAIN:?}
if [ ! -f /var/lib/samba/private/sam.ldb ]; then
    rm -f /etc/samba/smb.conf
    samba-tool domain provision --server-role=dc --dns-backend=SAMBA_INTERNAL --use-rfc2307 \
        --realm="$REALM" --domain="$DOMAIN" --host-name="$(hostname -s)" \
        --adminpass="$(cat /run/secrets/samba_admin_password)" \
        --option="tls enabled = yes" --option="tls keyfile = /etc/samba/tls/dc.key" \
        --option="tls certfile = /etc/samba/tls/dc.crt" --option="tls cafile = /etc/samba/tls/ca.crt" \
        --option="ldap server require strong auth = yes" --option="dns forwarder = 127.0.0.1" \
        --option="server services = -smb -nbt -winbindd -kccsrv -drepl" \
        --option="disable netbios = yes"
    # Password policy: 12+ characters, complexity, history 5; lock out after 10 bad tries for 15 minutes
    samba-tool domain passwordsettings set --complexity=on --min-pwd-length=12 --history-length=5 \
        --account-lockout-threshold=10 --account-lockout-duration=15 --reset-account-lockout-after=15
fi
exec samba --foreground --no-process-group --debug-stdout --debuglevel=1
