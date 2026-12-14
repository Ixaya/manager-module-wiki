<?php

defined('BASEPATH') or exit('No direct script access allowed');

/*
|--------------------------------------------------------------------------
| Accepted attachment types
|--------------------------------------------------------------------------
|
| MIME type => extension the file is stored with. The map is authoritative in
| both directions: a declared type that is not a key is refused, and the stored
| extension comes from here, never from the uploaded file name.
|
| svg and html are left out on purpose: both run script from the app's origin.
|
*/
$config['wiki_attachments_allowed_mime'] = [
	'image/png' => 'png',
	'image/jpeg' => 'jpg',
	'image/gif' => 'gif',
	'image/webp' => 'webp',
	'application/pdf' => 'pdf',
	'text/plain' => 'txt',
	'text/markdown' => 'md',
	'text/csv' => 'csv',
];

/*
|--------------------------------------------------------------------------
| Largest accepted upload
|--------------------------------------------------------------------------
|
| Bytes. 10 MiB, and it must fit the unsigned INT of wiki_page_attachments.
|
*/
$config['wiki_attachments_max_bytes'] = 10485760;

/*
|--------------------------------------------------------------------------
| Where the files are written
|--------------------------------------------------------------------------
|
| A `private/` storage URI: outside the web root, so the only way to a stored
| file is the module's own serving method. The year/month directory and the
| generated file name are appended by the service.
|
*/
$config['wiki_attachments_storage_path'] = 'private/wiki/attachments';

/*
|--------------------------------------------------------------------------
| Public path of an attachment
|--------------------------------------------------------------------------
|
| The route the controller mounts. It carries the row id, never the name the
| client sent.
|
*/
$config['wiki_attachments_url_prefix'] = '/wiki/attachments';
