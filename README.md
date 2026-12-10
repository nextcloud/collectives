<!--
  - SPDX-FileCopyrightText: 2020 Nextcloud GmbH and Nextcloud contributors
  - SPDX-License-Identifier: AGPL-3.0-or-later
-->

# ⭐ Collectives

[![REUSE status](https://api.reuse.software/badge/github.com/nextcloud/collectives)](https://api.reuse.software/info/github.com/nextcloud/collectives)

Your space to collaboratively write and organize. Collectives is designed for groups and communities
to structure shared knowledge and cultivate trust.

![Screenshot of Nextcloud Collectives](https://raw.githubusercontent.com/nextcloud/collectives/main/docs/assets/desktop-screenshot.png)

## Why use Collectives?

* **👥 Non-hierarchical at its core**: Each collective is backed by a
  [Nextcloud Team](https://docs.nextcloud.com/server/latest/user_manual/en/groupware/contacts.html#teams) - its
  content is owned by the group, not a single user.
* **📝 Collaborative page editing** thanks to the [Text app](https://github.com/nextcloud/text).
* **🔤 Well-known [Markdown](https://en.wikipedia.org/wiki/Markdown) syntax** for page formatting.
* **🔎 Full-text search** to find content straight away.

## 📚 Documentation

* **[📙 Documentation for users and user groups](https://docs.nextcloud.com/server/latest/user_manual/en/collectives/index.html)**
* **[📗 Documentation for administrators](https://docs.nextcloud.com/server/latest/admin_manual/collectives/index.html)**
* **[📘 Documentation for developers](DEVELOPING.md)**
* **[⚙️ OCS API](openapi.json)** - best viewed with the [OCS API Viewer app](https://apps.nextcloud.com/apps/ocs_api_viewer)

## 💬 Contact

In case of questions or feedback, you can join [the community](https://help.nextcloud.com/tag/collectives-app).

We're also available at [our public Collectives conversation](https://cloud.nextcloud.com/call/2618694936) if you
want to join the discussion.

## 🔍 Audit log

With the admin_audit app enabled, these actions are logged:

| Operation | Logged when |
|---|---|
| `collectives.collective.created` | A collective is created |
| `collectives.collective.trashed` | A collective is moved to the trash |
| `collectives.collective.restored` | A collective is restored from the trash |
| `collectives.collective.deleted` | A collective is deleted permanently from the trash, optionally with its team |
| `collectives.collective.purged` | A collective is deleted permanently because its team was deleted |
| `collectives.collective_permission.updated` | The member level required to edit pages or create shares is changed |
| `collectives.page.deleted` | A page is deleted permanently from the page trash |

## 🚧 Development setup

See [DEVELOPING.md](DEVELOPING.md) to set up a development environment and learn how to contribute.

## 📦 Installation

Install directly from the [Nextcloud App Store](https://apps.nextcloud.com/apps/collectives).

## 🔣 Translations

Collectives translations are managed as part of the [Nextcloud project on Transifex](https://explore.transifex.com/nextcloud/nextcloud/).

## ©️ License

AGPL v3 or later. See [COPYING](COPYING) for the full license text.
