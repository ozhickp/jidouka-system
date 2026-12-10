<?php
$TARGET     = 'picking_yard';
$PAGE_TITLE = 'HDE Picking Yard';

// Suara alarm saat ada request yang menunggu.
// Ganti dengan file suara sendiri: taruh file (mp3/wav/ogg) di folder assets/ lalu tulis namanya di sini.
// Kalau file tidak ditemukan (atau dikosongkan: ''), halaman memakai bunyi beep bawaan browser.
$ALARM_SOUND = 'assets/alarm/alarm_py2.mp3';

include 'monitoring_request_view.php';