#!/bin/bash
# Run in Oracle Cloud Shell: keeps trying to make a free Ampere A1 server (2 OCPU / 12 GB by default)
# until Oracle has room, then the server installs Masmari by itself (deploy/oracle/install.sh).
#   curl -fsSL <raw url of this file> -o a1.sh && bash a1.sh
# Options: OCPUS=2 MEM=12 DISK=100 TRIES=300 WAIT=60 NAME=masmari-a1 bash a1.sh
set -uo pipefail
OCPUS="${OCPUS:-2}"; MEM="${MEM:-12}"; DISK="${DISK:-100}"
TRIES="${TRIES:-300}"; WAIT="${WAIT:-60}"; NAME="${NAME:-masmari-a1}"
REPO="${REPO:-hakamiraqi/File-manager-}"
SCRIPT_REF="${SCRIPT_REF:-claude/project-thread-rl5c8l}"
SHAPE=VM.Standard.A1.Flex
[ -n "${OCI_TENANCY:-}" ] || { echo "Run this inside Oracle Cloud Shell." >&2; exit 1; }
C="${COMPARTMENT:-$OCI_TENANCY}"

existing=$(oci compute instance list -c "$C" --all --display-name "$NAME" 2>/dev/null | jq -r '[.data[]? | select(."lifecycle-state"=="RUNNING" or ."lifecycle-state"=="PROVISIONING")][0].id // empty')
[ -n "$existing" ] && { echo "Server $NAME already exists."; new=$existing; }

if [ -z "${new:-}" ]; then
    AD=${AD:-$(oci iam availability-domain list -c "$C" --query 'data[0].name' --raw-output)}
    IMG=${IMG:-$(oci compute image list -c "$C" --operating-system "Canonical Ubuntu" --operating-system-version "24.04" \
          --shape "$SHAPE" --sort-by TIMECREATED --sort-order DESC --all | jq -r '.data[0].id // empty')}
    SUBNET="${SUBNET:-$(oci network subnet list -c "$C" --all | jq -r '[.data[] | select(."prohibit-public-ip-on-vnic"==false and ."lifecycle-state"=="AVAILABLE")][0].id // empty')}"
    [ -n "$IMG" ] && [ -n "$SUBNET" ] || { echo "No Ubuntu 24.04 image or public subnet found." >&2; exit 1; }
    SSH_PUB="${SSH_PUB:-$HOME/.ssh/id_rsa.pub}"
    [ -f "$SSH_PUB" ] || ssh-keygen -q -t rsa -b 4096 -N '' -f "${SSH_PUB%.pub}"
    cat > /tmp/masmari-a1-userdata.sh <<EOF
#!/bin/bash
su - ubuntu -c 'curl -fsSL https://raw.githubusercontent.com/$REPO/$SCRIPT_REF/deploy/oracle/install.sh -o masmari.sh && MASMARI_BG=1 bash masmari.sh > masmari-install.log 2>&1'
EOF
    echo "Trying to create $NAME: ${OCPUS} OCPU / ${MEM} GB RAM / ${DISK} GB disk (every ${WAIT}s, up to $TRIES tries)"
    for i in $(seq 1 "$TRIES"); do
        echo "$(TZ=Asia/Baghdad date +%H:%M) try $i: asking Oracle..."
        out=$(oci --no-retry compute instance launch -c "$C" --availability-domain "$AD" --shape "$SHAPE" \
            --shape-config "{\"ocpus\":$OCPUS,\"memoryInGBs\":$MEM}" --boot-volume-size-in-gbs "$DISK" \
            --subnet-id "$SUBNET" --image-id "$IMG" --display-name "$NAME" --assign-public-ip true \
            --ssh-authorized-keys-file "$SSH_PUB" --user-data-file /tmp/masmari-a1-userdata.sh 2>&1)
        new=$(jq -r '.data.id // empty' <<<"$out" 2>/dev/null)
        [ -n "$new" ] && break
        case "$out" in
            *"Out of host capacity"*|*InternalError*|*TooManyRequests*|*"Too many requests"*)
                msg=$(grep -o '"message": *"[^"]*"' <<<"$out" | head -1 | cut -d'"' -f4); echo "$(TZ=Asia/Baghdad date +%H:%M) try $i/$TRIES: ${msg:-no capacity} -> retry in ${WAIT}s"; sleep "$WAIT";;
            *)
                echo "Unexpected error (send a screenshot):"; echo "$out" | grep -iE '"message"|"code"|error' | head -5; exit 1;;
        esac
    done
    [ -n "${new:-}" ] || { echo "All tries used. Run it again later."; exit 1; }
fi

echo "SUCCESS: server created, waiting for it to start..."
for i in $(seq 1 60); do
    st=$(oci compute instance get --instance-id "$new" | jq -r '.data."lifecycle-state"')
    [ "$st" = RUNNING ] && break; sleep 10
done
NEWIP=$(oci compute instance list-vnics --instance-id "$new" | jq -r '.data[0]."public-ip"')
echo "Server $NAME is RUNNING. IP: $NEWIP"
echo "Masmari installs itself now (about 20-30 min). Site: https://masmari.${NEWIP//./-}.sslip.io"
echo "Install log:  ssh -o StrictHostKeyChecking=accept-new ubuntu@$NEWIP tail -f masmari-install.log"
