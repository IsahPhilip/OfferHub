<?php
if (extension_loaded('apcu')) {
    $key = 'test_key';
    $value = 'Hello, APCu!';
    apcu_store($key, $value, 300); // Cache for 5 minutes
    echo apcu_fetch($key) ?: 'Cache miss';
} else {
    echo 'APCu extension not loaded';
}
?>