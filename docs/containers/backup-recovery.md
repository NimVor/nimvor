# Application backups and disaster recovery

A backup of an application is one archive: its Compose file, its settings (including passwords) and the files of every
volume. The application is stopped while it is copied, so a database inside it is copied whole.

## Set up copies off the server

Without this, a backup is lost together with the server.

1. **Backups → Remote storage:** add a storage and test it. S3-compatible covers Amazon S3, Cloudflare R2, Backblaze
   B2, Wasabi and MinIO; SFTP covers any SSH server; also FTPS, Google Drive and a mounted folder.
2. **Containers → Backup destinations:** tick up to five storages and say how many copies of each application each
   keeps (0: all). Decide whether accounts may delete or download their own backups.
3. **Backups → export the backup key** with a passphrase, and keep the file and the passphrase somewhere else.
   **Without the key the copies cannot be read by anyone.**

Every manual and scheduled backup is then encrypted (AES-256-GCM), uploaded, read back from the storage and compared
with the original. A copy counts only when that check passes. Each upload is tried three times. If one fails, the
backup stays on the server, the job is marked failed and a notification is sent; **Copy again** on the backup retries.

Safety copies NimVor takes before an update or a restore stay on the server only.

A storage holds two objects per backup, `apps/<application>__<file>.enc` and `.meta`. Both are encrypted.

## Restore

- **On the server:** open the application's backups, tick the confirmation and choose Restore. What is there now is
  backed up first and put back if the restore does not come up.
- **Only in storage:** choose *Show backups that are only in storage*. The copy is downloaded, checked, then restored.

Removing an application removes its backups on the server. Copies in storage stay until retention removes them or the
account deletes the backup; **Containers → Recovery** shows them.

## Recover onto a new server

1. Install NimVor, and Docker with Compose.
2. **Backups → import key** with the key file and passphrase. Do this before the new server makes a backup of its own:
   a key that exists is not replaced.
3. Add the same storage and tick it under **Backup destinations**.
4. Create the accounts and their plans (or restore them from account backups).
5. **Containers → Recovery:** choose the storage, then for each application choose the backup and the account.

The application is created with the limits of the account's plan, its settings and data put back. It counts against
the plan like a new one. If anything fails, nothing is left behind.

**Not restored:** websites and domains (publish each application again), and applications an administrator wrote by
hand under Containers → Applications, which have no backups.

## Limits

- Encrypting needs free disk space for one more copy of the archive while it is sent.
- Checking a copy downloads it again, so each backup transfers twice its size.
- Progress is reported by stage (uploading, checking), not as a percentage.
- If a new server already uses a local port an application needs, recovery refuses and says so.

## What has been verified

Against a real Docker: back up, copy to a folder storage, remove the application, recover it, with file owners, modes
and the private port intact. Upload, check, listing, retention, tampering and ownership are covered by tests with a
folder storage. **S3 and SFTP transfers of application backups have not been run against a real service**; they use
the clients website backups already use.

## What disaster recovery was tested with

`TestRealHostDisasterRecovery` deploys an application, backs it up off the server, destroys its containers, volumes,
files, local backups and state, and recovers it on a fresh agent state from the remote copy and the exported key. It
checks a file's checksum, its owner, a secret, the memory limit and an HTTP answer. It passed on real Docker with a
storage folder, an S3-compatible server (versitygw, including a 200 MB multipart upload) and an OpenSSH SFTP server with
a pinned host key.

Not tested: Amazon S3, Cloudflare R2, Backblaze B2 and Wasabi themselves, recovery onto a physically separate machine,
and the panel's recovery pages against a real server.
