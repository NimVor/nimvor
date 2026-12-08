<?php

return [
    [
        'id' => 'do-i-need-port-25',
        'q' => 'Do I need port 25?',
        'a' => <<<'MD'
Yes, to deliver mail to other servers. Many providers block it; ask them to open it or relay through a smarthost.

NimVor opens `25/tcp`, `587/tcp` and `993/tcp` in the firewall when you set up the mail server, but it cannot open a block that sits at your provider. If mail never leaves the server, check outgoing port 25 with your provider first.
MD,
        'related' => [['Email', '/features/email'], ['Email server guide', '/services/email']],
        'keywords' => 'smtp blocked outgoing port 25 smarthost relay',
    ],
    [
        'id' => 'forged-mail-own-domain',
        'q' => 'Is my own domain protected from forged mail?',
        'a' => <<<'MD'
Yes. NimVor checks and refuses mail that claims to come from your own domains but does not.

In detail: mail that claims to come from a domain hosted on this server but arrives from outside is only treated as genuine when it is DKIM-signed by that domain. Anything else gets a heavy spam score from Rspamd, so it is filed into Junk or refused, depending on your thresholds. The switch is under **Hosting → Email → Spam filter**, so Rspamd must be installed and filtering on.
MD,
        'related' => [['Refuse forged mail from your own domains', '/resources/blog/refuse-forged-mail-from-your-own-domains'], ['Email server guide', '/services/email']],
        'since' => '2.13.0',
        'keywords' => 'spoofing own domain rspamd dkim sender',
        'check' => 'Existing answer kept; the added detail comes from agent/internal/mailmgr/antispoof.go. The "since" version is the CHANGELOG section containing the first forged-mail entry.',
    ],
    [
        'id' => 'which-dns-servers',
        'q' => 'Which DNS servers can NimVor manage?',
        'a' => <<<'MD'
BIND, NSD, Knot DNS and PowerDNS, as authoritative servers, with DNSSEC and one-click mail records.

BIND is the default. You can change it later under **DNS → Nameserver selection** (see the question about switching name servers).
MD,
        'related' => [['DNS guide', '/services/dns']],
        'check' => 'NSD is described in the guide as unable to sign zones, so DNSSEC is not available with NSD.',
    ],
    [
        'id' => 'where-is-webmail',
        'q' => 'Where is webmail?',
        'a' => <<<'MD'
At webmail.example.com on your own domain, over HTTPS, once email and webmail are set up.

An administrator installs Roundcube on **Hosting → Email**, then switches **Webmail on** and gives it a host name such as `webmail.example.com`, pointed at this server. Users sign in with their full mailbox address and password. If a domain has **Mail names** turned on, it also gets its own `webmail.<domain>`.
MD,
        'related' => [['Roundcube', '/addons/roundcube'], ['Email server guide', '/services/email']],
        'keywords' => 'roundcube',
    ],
    [
        'id' => 'set-up-email-for-a-domain',
        'q' => 'How do I set up email for a domain?',
        'a' => <<<'MD'
:::steps
1. Open **Hosting → Email**. If the mail server is missing, press **Install the mail server** (Postfix, Dovecot and OpenDKIM).
2. Type the **Mail server host name**, a full name such as `mail.example.com` whose DNS points at this server. Tick the confirmation and press **Set up and start**.
3. Press **Host email for a domain**, choose the website and press **Add domain**. NimVor creates a DKIM key and opens the domain's page.
4. Publish the DNS records listed under **Email authentication (DNS)**: press **Add to DNS zone** if the domain's DNS is hosted in NimVor, or create them at your DNS provider.
5. Press **Check DNS** to see whether the published records match.
6. Create mailboxes with **Create mailbox**.
:::

Ask your hosting provider to set the reverse DNS (PTR) of the server's address to the mail server host name; other mail servers look at it.
MD,
        'related' => [['Email server guide', '/services/email'], ['Email', '/features/email']],
        'popular' => true,
        'keywords' => 'postfix dovecot opendkim host email domain mx',
    ],
    [
        'id' => 'spf-dkim-dmarc',
        'q' => 'What are SPF, DKIM and DMARC, and which records does NimVor use?',
        'a' => <<<'MD'
They let other servers check that mail from your domain is genuine. On the domain's page, **Email authentication (DNS)** lists these records:

| Name | Type | Value |
|---|---|---|
| `@` | MX | the mail server host name, priority 10 |
| `@` | TXT (SPF) | `v=spf1 a mx ~all` |
| `<selector>._domainkey` | TXT (DKIM) | `v=DKIM1; k=rsa; p=<public key>` |
| `_dmarc` | TXT (DMARC) | `v=DMARC1; p=none; rua=mailto:postmaster@<domain>` |

The DKIM selector looks like `nimvor202612` and the key is RSA 2048, created per domain. DMARC starts at `p=none` (report only); tighten it once mail flows.

**Add to DNS zone** adds the missing records to the zone when the domain's DNS is hosted in NimVor. **Check DNS** looks up what is published and tests it against this server.

> [!NOTE]
> A zone created with "Add the usual records" gets its own SPF in a slightly different form (`v=spf1 +a +mx +ip4:<address> ~all`). Keep only one SPF record per name.
MD,
        'related' => [['Email server guide', '/services/email'], ['DNS guide', '/services/dns']],
        'keywords' => 'txt record selector _domainkey _dmarc check dns',
        'check' => 'The +ip4 SPF form comes from DnsService::spf in the panel; the zone template checkbox label is from the DNS guide.',
    ],
    [
        'id' => 'mail-dns-hosted-elsewhere',
        'q' => 'My DNS is hosted elsewhere. Which mail records do I add?',
        'a' => <<<'MD'
Create the same records at your DNS provider that the domain's page lists: the MX, the SPF, DKIM and DMARC TXT records (see the SPF, DKIM and DMARC question). Copy the DKIM value exactly; long values may need to be entered as one string. Also add an A record for the mail server host name that points at this server, and for `mail.<domain>` and `webmail.<domain>` if you use **Mail names**.

Then press **Check DNS** on the domain's page. It looks up the published records and tests them against this server, so a record that has not spread yet shows as missing until it has.

The reverse DNS (PTR) of the server's address is set by your hosting provider, not in DNS zones.
MD,
        'related' => [['Email server guide', '/services/email']],
        'check' => 'The advice about entering long DKIM values as one string is general DNS practice, not from NimVor code.',
        'keywords' => 'external dns cloudflare registrar mx txt',
    ],
    [
        'id' => 'mailboxes-and-forwarders',
        'q' => 'How do I create a mailbox or a forwarder?',
        'a' => <<<'MD'
Open the domain's page under **Hosting → Email** (or the **Email** tab of the website).

- **Create mailbox**: enter the **Address**, a **Password** of at least 10 characters (or **Generate a strong password**) and a **Quota (MB)**; 0 means no quota. The password is not shown again.
- **Add forwarder**: enter the address (`*` means all other addresses, a catch-all) and **Deliver to** up to 50 destinations.
- The pencil icon changes a mailbox's quota or password; the filter icon opens **Filters and autoresponder**.

Customers' mail apps use IMAP on the mail host, port 993 (SSL/TLS), and SMTP on port 587 (STARTTLS) with sign-in, and the full address as user name. The card **Mail app settings** shows the exact values.
MD,
        'related' => [['Email server guide', '/services/email']],
        'keywords' => 'catch-all alias quota imap smtp password forgotten',
    ],
    [
        'id' => 'spam-filter-and-greylisting',
        'q' => 'How does the spam filter (Rspamd) and greylisting work?',
        'a' => <<<'MD'
Administrators open **Hosting → Email → Spam filter**, press **Install Rspamd** and switch on **Filter incoming mail**. Two scores control what happens: mail from **Junk from score** (default 6) goes to the mailbox's Junk folder, and mail from **Refuse from score** (default 15) is refused while the sender is still connected, so the sender gets a bounce and nothing disappears silently. Lower scores catch more spam but risk false positives.

**Greylisting** (under the Email tools in the sidebar) temporarily defers mail from unknown senders. It has its own periods, trusted hosts and common mail providers, and a report page. If its service fails, Postfix accepts the mail rather than blocking it.
MD,
        'related' => [['Email server guide', '/services/email']],
        'keywords' => 'junk score reject greylist spam',
        'check' => 'Greylisting default periods were not checked, so none are stated.',
    ],
    [
        'id' => 'mail-ports-and-tls',
        'q' => 'Which mail ports and encryption does NimVor use?',
        'a' => <<<'MD'
| Port | Use |
|---|---|
| 25 | Mail between servers |
| 587 | Mail apps send, STARTTLS, with sign-in |
| 993 | Mail apps read mail with IMAP over SSL/TLS |
| 465 | Sending over SSL/TLS from the first byte, optional |

Switch on **Sending on port 465** (Hosting → Email) for networks that block 587; the sign-in rules are the same and `465/tcp` is opened in the firewall. Users are only offered IMAP over TLS and authenticated submission. Dovecot requires TLS 1.2 or later by default; you can raise it to 1.3 under **Oldest TLS version** on the Mail server page. A mail app that shows a certificate warning should use the server's mail host name, or turn on **Mail names** for the domain.
MD,
        'related' => [['Email server guide', '/services/email'], ['Firewall', '/services/firewall']],
        'keywords' => 'smtps imap starttls certificate warning 465 587 993',
    ],
    [
        'id' => 'mail-queue',
        'q' => 'How do I look at the mail queue?',
        'a' => <<<'MD'
Open **Mail queue** under **Hosting → Email** in the sidebar. It lists the messages waiting and can show **Message headers**, **Deliver now**, **Hold**, **Release** and **Delete**. The queue shows why delivery was deferred. From a terminal:

```bash
$ postqueue -p
$ journalctl -u postfix -n 50 --no-pager
```

The **Mail log** on the Mail server page shows the same log in the panel.
MD,
        'related' => [['Email server guide', '/services/email']],
        'keywords' => 'postfix deferred stuck mail not leaving',
    ],
    [
        'id' => 'dns-zones-and-records',
        'q' => 'How do I create a DNS zone and add records?',
        'a' => <<<'MD'
:::steps
1. An administrator first sets the **DNS name servers** (for example `ns1.example.com, ns2.example.com`) and the **Default IPv4 for new zones** in Settings.
2. Open **Hosting → DNS** and press **New zone**. Leave **Add the usual records** ticked to get name server records, `@` and `www`, an SPF TXT record and a CAA record for `letsencrypt.org`.
3. Open the zone and press **Add record**. The record types are A, AAAA, CNAME, MX, TXT, NS, SRV, CAA and PTR. Use `@` for the zone itself.
4. At your registrar, set the same name servers for the domain.
:::

Every change is checked and loaded at once; if the DNS server refuses it, nothing changes. If a name server is a name inside the zone it serves, the registrar also needs glue records.
MD,
        'related' => [['DNS guide', '/services/dns'], ['Manage DNS zones, records and DNSSEC', '/resources/blog/manage-dns-zones-records-and-dnssec']],
        'keywords' => 'nameserver ns glue a record cname registrar',
    ],
    [
        'id' => 'switch-nameserver-software',
        'q' => 'Can I switch between BIND, NSD, Knot DNS and PowerDNS?',
        'a' => <<<'MD'
Yes. Open **DNS → Nameserver selection**, choose one, tick the confirmation and press **Select nameserver**. NimVor installs it if needed, writes its configuration for the existing zones, checks it, stops the current server and starts the new one. If anything fails, the old server is started again. DNS answers pause for a moment during the switch.

> [!WARNING]
> DNSSEC keys cannot move between name servers. Switching signs signed zones again with new keys, so replace the DS record at each registrar, or serves them unsigned with NSD (remove the DS record first).
MD,
        'related' => [['DNS guide', '/services/dns']],
        'keywords' => 'change nameserver software pdns knot nsd bind',
    ],
    [
        'id' => 'dnssec-ds-record',
        'q' => 'How do I turn on DNSSEC and what is the DS record?',
        'a' => <<<'MD'
On the zone's page, administrators see a **DNSSEC** card. Press **Turn on DNSSEC**: the name server creates keys and signs the zone. Then publish one of the **DS records** shown (key tag, algorithm, digest type and digest; SHA-256 is the usual choice) at the domain's registrar. Until it is there, the signatures are not trusted.

Remove the DS record at the registrar before you **Turn off DNSSEC**, or the domain may stop resolving for validating resolvers. NSD cannot sign zones.
MD,
        'related' => [['DNS guide', '/services/dns'], ['Manage DNS zones, records and DNSSEC', '/resources/blog/manage-dns-zones-records-and-dnssec']],
        'check' => 'The advice to remove the DS record before turning DNSSEC off is standard practice; the guide text says the turn-off needs the DS removed but was cut off when read.',
        'keywords' => 'ds digest registrar signed zone',
    ],
    [
        'id' => 'check-dns-propagation',
        'q' => 'How do I check that a DNS change has spread?',
        'a' => <<<'MD'
Ask the name server directly and a public resolver, and compare. Replace the names with your own:

```bash
$ dig +short A example.com @ns1.example.com
$ dig +short A example.com @1.1.1.1
$ dig +short MX example.com
$ dig +short TXT _dmarc.example.com
```

A record's TTL says how long resolvers may keep the old answer. For mail records, the **Check DNS** button on the domain's page does the lookups and compares them with what this server expects. On a NimVor zone the status shows **Live** once the server answers with the new serial.
MD,
        'related' => [['DNS guide', '/services/dns']],
        'keywords' => 'propagation ttl nslookup',
    ],
    [
        'id' => 'email-deliverability-checklist',
        'q' => 'My mail goes to spam or is not delivered. What can I check in NimVor?',
        'a' => <<<'MD'
Work through what the server controls:

:::steps
1. Press **Check DNS** on the domain's page and fix every missing SPF, DKIM, DMARC or MX record.
2. Ask your provider whether outgoing port 25 is open, and to set the reverse DNS (PTR) of the server's address to the mail server host name.
3. Open the **Mail queue** to see why messages were deferred, and read the **Mail log**.
4. Use **Tools** under Email to see how mail to an address is routed.
5. Check that sending accounts are within **Sending limits**.
:::

Large providers may still file new servers in spam until the address builds a reputation; NimVor cannot control that.
MD,
        'related' => [['Email server guide', '/services/email']],
        'keywords' => 'spam folder blacklist reverse dns ptr reputation bounce',
        'check' => 'The note on reputation at large providers is general knowledge, not from NimVor code.',
    ],
];
