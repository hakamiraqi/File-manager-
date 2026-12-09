#!/bin/bash
# Grows the root partition and filesystem to the EBS volume's size (after "Modify volume" in AWS).
# Safe to run any time: with nothing new to use it only prints the state.
set -u
echo "== before"; df -h / | tail -1; lsblk -o NAME,SIZE,TYPE,MOUNTPOINT
SRC=$(findmnt -no SOURCE /)                       # e.g. /dev/nvme0n1p1 or /dev/root
[ "$SRC" = /dev/root ] && SRC=/dev/$(lsblk -rno NAME,MOUNTPOINT | awk '$2=="/"{print $1}')
PART=$(basename "$SRC")
DISK=$(lsblk -no PKNAME "/dev/$PART" | head -1)
NUM=$(cat "/sys/class/block/$PART/partition")
echo "root: /dev/$PART on /dev/$DISK partition $NUM"
sudo growpart "/dev/$DISK" "$NUM" || echo "(growpart: nothing to grow)"
FS=$(findmnt -no FSTYPE /)
if [ "$FS" = xfs ]; then sudo xfs_growfs /; else sudo resize2fs "/dev/$PART"; fi
echo "== after"; df -h / | tail -1
echo "== biggest folders"; sudo du -xh --max-depth=2 /home/ubuntu /var/lib/docker 2>/dev/null | sort -rh | head -12
