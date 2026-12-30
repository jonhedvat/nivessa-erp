<?php
// Wishlists: website hearts + requests and in-store Customer Wants in one list
// (Sarah, 2026-12-29). Required inside web.php's auth group.
Route::get('/wishlists', 'WebsiteAdmin\WishlistsController@index')->name('wa.wishlists');
Route::get('/wishlists/for-contact/{id}', 'WebsiteAdmin\WishlistsController@forContact')->where('id', '[0-9]+')->name('wa.wishlists.forContact');
Route::post('/wishlists/request/{id}', 'WebsiteAdmin\WishlistsController@setStatus')->where('id', '[a-f0-9]{24}')->name('wa.wishlists.status');
