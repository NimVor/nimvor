# Development mail inbox

**Server → Mail inbox** (admin only) catches the mail your websites and
applications send while you develop, so a test never reaches a real person. Every
message is kept and none is delivered: the inbox is a small SMTP server inside
the NimVor agent that has no code to send mail on.

It is **off until you turn it on**, and listens on `127.0.0.1` only (default
port 1025, changeable).

## Getting mail into it

- **A PHP website:** website → Advanced → *Capture this website's mail*. Its
  `sendmail_path` then submits to the inbox on `127.0.0.1` and nowhere else
  (the `--smtp` option of NimVor's sendmail accepts only this machine, ports
  1024 and up). If the inbox is off, that website's mail **fails** instead of
  falling back to real delivery. Only an administrator can switch this on,
  because the inbox is the administrator's to read.
- **Any application with SMTP settings:** host `127.0.0.1`, the port shown on
  the page, no encryption. Any user name and password are accepted and not
  kept.

## Reading it

- A searchable list (sender, recipients, subject, text), newest first.
- Each message shows the envelope, every header, the plain text, the HTML and
  the attachments. Download the original as `.eml`.
- **HTML is shown in a sandboxed frame** with its own policy: no scripts, no
  forms, no links out and **no remote pictures** (so a message cannot call
  home or track opening). Only images inside the message (data URLs) show.
- **Attachments are always downloads**, never opened by the browser, under a
  harmless file name (no folders or unusual characters), up to 10 MB.
- Messages are files in NimVor's state folder (`mailcatch/`), readable by root
  only. The oldest are removed beyond the limits (default 500 messages or
  256 MB).

## Limits

- No STARTTLS, no real authentication, no relay by design.
- Character sets other than UTF-8, ASCII and ISO-8859-1/Windows-1252 are shown
  as far as they are valid UTF-8.
- Mail an application sends to a real SMTP server (not the inbox) is not
  captured; only capture mode and SMTP settings pointed at the inbox are.
- Tested on a real host (a real PHP `mail()` through NimVor's sendmail into the
  real inbox) on Ubuntu 24.04 x86_64. Other distributions are covered by unit
  tests only.
