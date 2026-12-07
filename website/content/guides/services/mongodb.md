---
title: MongoDB with NimVor
summary: Install MongoDB from its own repository, create databases and users, turn on authentication safely, browse documents, back up, and copy a database from another server.
updated: 2.16.1
applies: MongoDB 8.0 on Ubuntu, Debian, AlmaLinux, Rocky Linux and RHEL 9
status: verified
related: postgresql, nodejs, redis
---
MongoDB stores documents (JSON-like records) instead of rows in tables. NimVor installs it from MongoDB's own package repository, creates databases and users, and gives you a browser for collections and documents. Customers can manage only their own prefixed databases from their website.

## Overview

| Task | Where in the panel |
|---|---|
| Add the repository, install, restart, stop, start | **MongoDB** (in the **Server** section of the menu) |
| Databases, users, backups | The tabs **Databases**, **Users**, **Backups** |
| Copy a database from another MongoDB server | **Remote servers** tab |
| Port, bind address, authentication, config file | **Configuration** tab |
| The server log | **Log** tab |
| Browse collections and documents | The browser, opened from a database |
| A customer's own databases | **Websites → (site) → MongoDB** |

## How NimVor integrates it

The panel never talks to MongoDB. The agent runs `mongosh`, `mongodump` and `mongorestore` against the local server, using only named actions. Names are checked against strict patterns before they go into any script, and passwords are fed on standard input, never on a command line.

MongoDB is **local only** by default: it listens on `127.0.0.1`, port 27017, and applications connect to `mongodb://127.0.0.1:27017`. The server's main configuration file is `/etc/mongod.conf`.

When authentication is on, NimVor manages the server as its own administrator, `nimvorAdmin` (in the `admin` database). The connection string for that account is kept in `/etc/nimvor/mongo-admin.uri`, readable by root only.

## Install

![The MongoDB page before installation: add the repository, then install the server (NimVor panel, version 2.16.1)](/assets/docs/panel-mongo.jpg)

MongoDB is not in the base operating-system repositories, so installation is two steps on the **MongoDB** page:

:::steps
1. Under "Install MongoDB", click **Add repository** and confirm. NimVor adds MongoDB Inc.'s signed 8.0 repository. The signing key is fetched over TLS from `pgp.mongodb.com` and trusted for this repository only.
2. Click **Install MongoDB** and confirm. The package `mongodb-org` (server, shell and tools) is installed, and the `mongod` service is enabled and started. Both steps run as background jobs.
:::

The repository is offered on Ubuntu, Debian and the RHEL family. On any other system the page says so. Installing needs the package permission.

Files NimVor writes for the repository:

| Family | Files |
|---|---|
| Ubuntu and Debian | `/etc/apt/keyrings/nimvor-mongodb-8.0.asc` and `/etc/apt/sources.list.d/nimvor-mongodb-8.0.sources` |
| AlmaLinux, Rocky, RHEL | `/etc/yum.repos.d/nimvor-mongodb-8.0.repo` |

## Databases and users

On the **Databases** tab, click **Add database**. The name may contain letters, digits, `_` and `-` (up to 63 characters). A MongoDB database only exists once it has a collection, so NimVor creates an empty one. Switch on "Also create a user for this database" to create a user in the same step.

On the **Users** tab, **Add user** creates a user in one database with a role:

| Role as shown | MongoDB role |
|---|---|
| Read & write | `readWrite` (the default) |
| Read only | `read` |
| DB admin | `dbAdmin` |
| Owner | `dbOwner` |

Passwords must be 8 to 256 characters. Each user belongs to one database. From the database list you can also change a password, attach a short **note** (visible to administrators only), select several databases and **Delete selected**, or **Back up** a database that has no backup yet.

Connection string for an application, with authentication on:

```bash
$ mongosh "mongodb://shop_user:PASSWORD@127.0.0.1:27017/shop"
```

## Turn on authentication

A fresh MongoDB installation accepts local connections without a password. Switch authentication on once you have users:

:::steps
1. Click **Root password** (or **Configuration → Admin password**) and set the password of `nimvorAdmin`. Store it safely: NimVor keeps only the connection string.
2. Open **Configuration** and click **Enable auth**, or tick "Require authentication" under **Edit settings**. MongoDB restarts.
3. From then on every client, your applications included, must authenticate.
:::

> [!WARNING]
> NimVor refuses to enable authentication until the admin password is set, because otherwise everyone would be locked out. If MongoDB fails to restart after a change, the previous configuration file is restored automatically.

**Disable auth** turns it off again (after a confirmation) and removes the stored admin connection string.

## Configuration tab

It shows the port, the bind IP, whether authentication is required, the data path and the config file path. **Edit settings** changes the port (1 to 65535), the bind IP (comma-separated addresses) and authentication, then restarts the service. **Edit config file** replaces the whole file (up to 256 KB). In both cases the working file is restored if MongoDB does not start.

```yaml
# file: /etc/mongod.conf
net:
  port: 27017
  bindIp: 127.0.0.1
security:
  authorization: enabled
```

> [!WARNING]
> Keep the bind IP on `127.0.0.1` unless remote access is truly intended, and then turn authentication on and restrict the port in the [firewall](/services/firewall).

## The document browser

Open a database from the list to browse its collections. A collection has the tabs **Documents**, **Aggregation**, **Indexes**, **Schema**, **Validation**, **Stats** and **Users**. You can filter with JSON, sort, choose fields, insert, edit and delete documents, update many at once, create and drop indexes, **Import** a JSON array or one-object-per-line file, and **Export** as `.json` or `.jsonl`. Rename, empty and drop collections from the "More actions" menu. Customers get the same browser, limited to their own databases.

## Backups

The **Backups** tab lists gzip `mongodump` archives. Choose a database and click **Back up now**. Archives are named `<timestamp>_<database>.archive.gz` and kept under `/var/backups/nimvor/mongo/` unless the agent's backup folder was changed. **Restore** loads the archive back into that database (documents with the same `_id` are overwritten) and **Delete** removes an archive. Large backups and restores run as background jobs.

> [!NOTE]
> Backups stay on the same server. Copy the folder elsewhere for protection against losing the disk.

## Copy a database from another server

On the **Remote servers** tab, **Add remote server** with a name, host, port, user, auth database and password (TLS is optional). NimVor tests the connection before saving. The password is stored encrypted and never shown again. Then use **Get DB** to copy one of the remote server's databases onto this one, optionally dropping the local database first.

## Where the files are

| What | Path |
|---|---|
| Configuration | `/etc/mongod.conf` |
| Service | `mongod.service` |
| Data | `/var/lib/mongodb` |
| Log | `/var/log/mongodb/mongod.log` (unless `systemLog.path` says otherwise) |
| Admin connection string | `/etc/nimvor/mongo-admin.uri` |
| Backups | `/var/backups/nimvor/mongo/` |

## Service management and logs

Use **Restart** and **Stop** on the MongoDB page (or **Start MongoDB** when it is stopped). The **Log** tab shows the tail of the log, with a **Refresh** button.

```bash
$ systemctl status mongod --no-pager
$ sudo tail -n 50 /var/log/mongodb/mongod.log
$ mongosh --eval 'db.runCommand({ ping: 1 })'
```

## Security

- Keep MongoDB on loopback and authentication on. An open MongoDB without a password is a common cause of data theft.
- Give each application its own user with the lowest role it needs (`read` or `readWrite`).
- Use strong passwords; they are never written to logs.
- Removing MongoDB (the **Remove…** button) keeps `/var/lib/mongodb` and the configuration on disk. A server that holds databases needs an accepted backup warning and a typed confirmation.

## Troubleshooting

:::faq
### "Add repository" is not offered
MongoDB's repository is only available on Ubuntu, Debian and the RHEL family, and the release name must be readable from `/etc/os-release`. The page shows the reason.

### Enabling authentication is refused
Set the admin password first (**Root password**). NimVor will not turn authentication on without stored admin credentials.

### MongoDB does not restart after a settings change
NimVor puts the previous configuration back and restarts it, then reports the error. Check the **Log** tab and the config file syntax (YAML indentation).

### The page says MongoDB is running but databases could not be read
The admin credentials may be missing or wrong while authentication is on. Set the admin password again.

### Applications get "Authentication failed"
The user is defined in a specific database. Connect with that database as the authentication database, for example `?authSource=shop`.
:::

## Frequently asked questions

:::faq
### Is MongoDB reachable from the internet?
Not by default. It listens on 127.0.0.1 only.

### Can I remove it?
Yes. A server that holds databases needs an accepted backup warning and a typed confirmation, and the data stays on disk.

### Which version is installed?
MongoDB 8.0, from MongoDB Inc.'s repository.

### Can customers use it?
Yes. **Websites → (site) → MongoDB** lets a customer create databases and users whose names start with their account name followed by an underscore, plus browse and back them up.
:::
