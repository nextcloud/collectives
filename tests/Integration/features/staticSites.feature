# SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
# SPDX-License-Identifier: AGPL-3.0-or-later

Feature: staticSites

  # TODO(Publish): Enable the commented steps and scenarios once the CI provides a stub of the publish service, publishing fails without it
  Scenario: Fail to publish a website if publish website feature is disabled
    When user "jane" creates collective "BehatStaticSiteCollective"
    And occ command "config:app:set collectives publish_enabled --value false --type boolean" is run
    Then user "jane" fails to publish collective "BehatStaticSiteCollective" as website with slug "behat-static-site" with status 403

  Scenario: Publish a collective as website
    When occ command "config:app:set collectives publish_enabled --value true --type boolean" is run
    # And user "jane" publishes collective "BehatStaticSiteCollective" as website with slug "behat-static-site"
    # Then user "jane" sees website "behat-static-site" in collective "BehatStaticSiteCollective"
    # TODO(Publish): Test the archive download with the static site generator mock

  # Scenario: Fail to publish a website with a slug in use
  #   Then user "jane" fails to publish collective "BehatStaticSiteCollective" as website with slug "behat-static-site" with status 409

  Scenario: Fail to publish a website with an invalid slug
    Then user "jane" fails to publish collective "BehatStaticSiteCollective" as website with slug "Invalid Slug" with status 400

  Scenario: Publish permission is limited to admins by default
    When user "alice" joins team "BehatStaticSiteCollective" with owner "jane"
    Then user "alice" fails to publish collective "BehatStaticSiteCollective" as website with slug "Invalid Slug" with status 403

  Scenario: Allow members to publish, the request passes the permission check and fails due to the invalid slug
    When user "jane" sets "publish" level in collective "BehatStaticSiteCollective" to "Member"
    Then user "alice" fails to publish collective "BehatStaticSiteCollective" as website with slug "Invalid Slug" with status 400

  # Scenario: Republish a website with a new title
  #   When user "jane" republishes website "behat-static-site" of collective "BehatStaticSiteCollective" with title "New website title"

  # Scenario: Delete a website
  #   When user "jane" deletes website "behat-static-site" of collective "BehatStaticSiteCollective"
  #   Then user "jane" doesn't see website "behat-static-site" in collective "BehatStaticSiteCollective"

  Scenario: Trash and delete collective
    When occ command "config:app:delete collectives publish_enabled" is run
    Then user "jane" trashes and deletes collective "BehatStaticSiteCollective"
