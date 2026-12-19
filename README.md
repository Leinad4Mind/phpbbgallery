# phpBB Gallery

[![Tests](https://github.com/satanasov/phpbbgallery/actions/workflows/tests.yml/badge.svg)](https://github.com/satanasov/phpbbgallery/actions/workflows/tests.yml) [![Scrutinizer Code Quality](https://scrutinizer-ci.com/g/satanasov/phpbbgallery/badges/quality-score.png?b=master)](https://scrutinizer-ci.com/g/satanasov/phpbbgallery/?branch=master)

© 2008 - 2012 - [nickvergessen](https://web.archive.org/web/20131104154014/http://www.flying-bits.org/index.php)

© 2014 - 2025 - [Lucifer](https://www.anavaro.com)

© 2019 - 2026 - [Leinad4Mind](https://leinad4mind.top/forum)

Welcome to phpBB Gallery version 3.4.x, for phpBB 3.3.

This is direct port of [nickvergessen](https://github.com/nickvergessen)'s phpBB Gallery 1.1.6 for phpBB 3.0. As he has no time to support it or to port it, I have taken this on my self. The phpBB Gallery is very good project and I use it heavily. This is why I can't leave it and just wait for someone to port it or to create alternative.

This project will include only base core code and functioning add-ons which will expand this code.

## Database support

MySQL, MariaDB, PostgreSQL and SQLite are tested on every push. MSSQL (SQL Server 2022) has been checked by hand: the unit tests pass and the extensions install, uninstall and create albums, but it is not part of the automated tests.

## Add ons
 - Exif
 - ACP Import
 - ACP Cleanup

### Exif

Allows saving and visualization of EXIF (Exchangeable image file format) image information. Basically a bunch of stuff about the image - F-stop, ISO, aperture, speed, usage of flash... it could hold GPS coordinates...

### ACP Import

Allows bulk import of images.

### ACP cleanup

Bunch of functions related to DB and file system maintenance. Allows you to purge albums, move pictures, clean orphaned images, albums and comments...


## What's new in 3.4.3

3.4.3 is a bug fix release. It adds no new features and needs no new settings.

 - Search: a search by author with a wildcard and fewer letters than the minimum explains the minimum instead of failing.
 - Permissions: the random images list only shows images of albums whose images the viewer may view, and only an image the member can open can be reported.
 - Manage subscriptions only lists albums and images the member can still view.
 - Uploads: when every file is refused the form stays on the first step, and a second step without images stores and sends nothing.
 - Deleting a personal album empties the profile field, so posts and the profile no longer link to an album that does not exist.
 - Contests: the random images of a member's profile, a search sorted by rating or user name and next/previous on the image page no longer reveal the entries of a running contest.

## What's new in 3.4.2

3.4.2 is a bug fix release. It adds no new features and needs no new settings.

 - Contests: while a contest runs, the uploader and rating of its entries stay hidden everywhere (album sorts, search, top rated, member searches), and ratings are only accepted between the rating start and the contest end. Edited contest dates are saved in the ACP.
 - Privacy: search and the gallery index respect personal album access levels, search checks the search permission, and unapproved or hidden images stay out of the top rated list.
 - Permissions: moving an image to a personal album needs the move permission, the gallery administrator permissions are listed in the ACP permission forms, and moderator notifications are only offered to gallery moderators.
 - Hotlink protection matches the referrer host instead of any part of the URL.
 - Deleting an album in the ACP or UCP also removes its comments, ratings, reports and subscriptions. Deleting a personal album clears the profile field and the newest album statistic.
 - Uploads: guest names with multibyte characters are kept, the member is told the upload limit when too many files are picked, the description limit counts characters, too long image names are refused with a message, and stored images are held to the configured file size limit.
 - ACP Import: ZIP entries with special characters in their names are imported, and refused entries are removed.
 - Updating the image BBCode writes working links and refreshes posts that already use it.
 - A missing image or album answers with a 404 page.
 - Smaller fixes: the "Allow comments" personal setting is saved, the gallery log shows again after "Delete marked" is cancelled, and zero or negative images per page or image sizes are refused.

## Features

### Configuration:
 - File types: gif, jpg, jpeg, png and webp, and ZIP archives on upload (ACP option)
 - Limits for file size, image height and image width
 - Resize images on upload, and rotate them when editing
 - Comments and ratings can be turned on or off for the whole gallery
 - Thumbnails: GD version, quality and size
 - Images in 3 sizes: thumbnail, medium and full
 - Album pages: images per page, default sort, and which details to show (username, rating, comments, upload time...)
 - RRC (recent, random, comments): recent images, random images and recent comments on the gallery index, set up in the ACP
 - Search, also limited to some albums, with pages for recent, random, top rated, last commented and your own images
 - CAPTCHA for guests on upload and comments
 - Languages: English, Bulgarian, Dutch, French, German, Italian, Russian and Spanish (the add-ons have no Dutch or Spanish yet)
 - Add-ons: ACP Cleanup, ACP Import and EXIF

### Integration in phpBB:
 - Gallery link in the navigation bar (ACP option)
 - Number of gallery images in the board index statistics (ACP option)
 - Number of images, link to the personal album, and recent or random images in the user profile (ACP options)
 - `[image]` BBCode to show gallery images in posts
 - Available for prosilver styles

### Album / Permission-management:
 - Unlimited sub... subalbums depth
 - Copy permissions on create/edit album
 - Album-types: Category, album, contest (see later for more information)
 - "Album locked"-Option
 - Inherit function on setting permissions
 - Group- & User-based permissions
 - Image-permissions: view, view without watermark, upload, upload with approval, edit, delete, report, rate
 - Comment-permissions: view, post, edit, delete
 - Moderate-permissions: moderate comments, image: delete, edit, move, handle reports, approve/lock
 - Misc-permissions: View album, Number of allowed images (also unlimited), albums (for personal galleries)
 - Personal galleries (upload by owner only), with subalbums and management through UCP

### Images / Comments:
 - Hotlink prevention, with a list of allowed domains
 - EXIF data (with the EXIF add-on)
 - Watermark, with a minimum image width and height so small images are not covered
 - Report images
 - Upload several images at once (number set in the ACP)
 - Poster profile on comments: avatar, rank, posts, join date and signature
 - BBCodes, custom BBCodes and smilies in comments and image descriptions
 - Notifications for new images, comments, reports, images waiting for approval, and approved or refused images
 - Watch albums and images
 - Next/previous links, with the image name or a thumbnail (ACP option)
 - Albums with new images are marked unread

### Moderation:
 - Approval queue, open and closed reports, and moderator action log, for the whole gallery or one album
 - Approve, unapprove, lock, move, edit and delete images

### ACP:
 - Statistics overview
 - Resync options for counters and personal albums
 - Reset the ratings of an album
 - Gallery log
 - Daily cron task that removes unfinished uploads
 - Mass import (with the ACP Import add-on)
 - Cleanup (with the ACP Cleanup add-on): delete the images and comments of deleted users (or give them to the guest user), remove personal albums without an owner or of chosen users, remove files without a database entry and images without a file, and prune images

### Contests:
 - First timeperiod: Upload only, ratings and comments are not allowed, upload-username is hidden
 - Second timeperiod: No more upload, ratings are allowed, comments are not allowed, upload-username is hidden
 - End of contest: No more upload and ratings, comments are allowed, upload-username is displayed

### TODO

 - Make the [Highslide JS](https://highslide.com/download.php), [Shadowbox](https://www.shadowbox-js.com/download.html) and [Lytebox](https://web.archive.org/web/20130430051404/http://lytebox.com) plugins work again (these scripts must be downloaded separately because of their licence), or replace them with new ones
 - Link to the personal gallery and number of images in viewtopic (from 1.1.6, not ported yet)
 - Favorite images (from 1.1.6, not ported yet)
 - Points extension compatibility (add-on)

## Adding a new feature?

If you can make me think of it as core function I will add it. Such function is going to be the contests, the plupload support and jQuery based visualization libraries.

If you can't - you can always PR a event and write the function yourself.

## Contributing

If you want to contribute to this project do it as you will any other project - clone the repo and make a PR against it. I will review your code. Your code should be documented and your PR message should describe the changes you've made.

## Development roadmap?

As I said the 1.2 version will be primarily targeted as backwards compatible with phpBB Gallery 1.1.6 MOD (DB will be the same but you will have to manually move your images to the new location).

3.2.x is providing phpBB 3.2 compatibility and some code optimization. When initial release is done I will start adding features.

Version 3.3.x will be compatible to phpBB 3.3 and will have new features.

## Installation

This ext installs as every other phpBB extension:

 - Clone the repo to ext folder OR download the zip file and copy phpbbgallery to your ext folder
 - Go to ACP -> Customise -> Manage extensions
 - Activate phpBB Gallery
 - (optional) Activate needed extensions.

## Upgrading from 1.1.x

This is task that could not be automated. You will have to do some work. Just follow [this guide](https://www.phpbb.com/customise/db/extension/phpbb_gallery/faq/2181).

Regards,
Stanislav Atanasov

P.S.: You can get more support here - [Forum](https://www.phpbb.com/customise/db/extension/phpbb_gallery/support)
