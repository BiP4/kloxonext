#!/usr/bin/env sh
# KloxoNext - dns-01 validation of acme.sh through the DNS of the panel (own name servers or Cloudflare)

dns_kloxo_add() {
	sh /script/kn-wildcard txt-add "$1" "$2"
}

dns_kloxo_rm() {
	sh /script/kn-wildcard txt-rm "$1" "$2"
}
