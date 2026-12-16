# Humanities Commons

[![Build Status](https://travis-ci.org/mlaa/humanities-commons.svg)](https://travis-ci.org/mlaa/humanities-commons)

This is a WordPress plugin to implement BuddyPress functions, filters and actions for the [Humanities Commons](https://hcommons.org) multi-network setup. There is a separate repository for the HC WordPress application using this plugin: [mlaa/commons](https://github.com/mlaa/commons).

## Required Dependencies

[Shibboleth](https://github.com/mlaa/shibboleth)
[Commons In A Box](https://github.com/cuny-academic-commons/commons-in-a-box)

## Network group

Each network can nominate one of its own groups that new members join automatically. The setting is under Network Admin → Settings, in the "Network Group" section, and takes the group's slug, ID or URL; leaving it blank turns the feature off. A "new member" is anyone who is given the network's member type, whether at their first login or later. Each person is added to a given group only once, so someone who leaves the group is not put back in it, and nobody banned from the group is added. If the member type is given while BuddyPress is not yet set up, as during the login callback, the join happens on the person's next page load, provided they still hold the member type.

The same section has a checkbox to add all existing members of the network to the group; tick it and save the settings page. The bulk add runs in the background and starts within the hour. Each hourly cron pass works on it for at most fifteen minutes, so a large network is finished over several passes; to run a slice at once, use `wp cron event run hcommons_auto_join_group_backfill --url=<network main site>`. The checkbox is greyed out while a bulk add is pending, and its progress is shown underneath.

## Other Dependencies

We're still working on generalizing a lot of this code, so some dependencies may not be breaking and may change in the near future. In the meantime the most complete and current list of dependencies is in the main [composer.json](https://github.com/mlaa/commons/blob/master/composer.json) for Humanities Commons.
