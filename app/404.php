<?php
/** @var bool $ru */
$asset = fn(string $f) => '/assets/' . $f . '?v=' . filemtime(__DIR__ . '/../assets/' . $f);
?><!DOCTYPE html>
<html lang="<?= $ru ? 'ru' : 'uz' ?>">
<head>
<meta charset="utf-8">
<meta name="viewport" content="width=device-width, initial-scale=1">
<meta name="robots" content="noindex">
<title><?= $ru ? 'Страница не найдена' : 'Sahifa topilmadi' ?> | KursToday</title>
<link rel="icon" type="image/svg+xml" href="/logo/favicon.svg">
<link rel="stylesheet" href="<?= $asset('style.css') ?>">
</head>
<body class="nf">
  <main class="nf__box">
    <a href="<?= $ru ? '/ru/' : '/' ?>"><img src="/logo/favicon.svg" alt="KursToday" width="56" height="56"></a>
    <p class="nf__code">404</p>
    <h1><?= $ru ? 'Такой страницы нет' : 'Bunday sahifa yo‘q' ?></h1>
    <p><?= $ru ? 'Курсы валют на сегодня — на главной.' : 'Bugungi valyuta kurslari — bosh sahifada.' ?></p>
    <p class="nf__links">
      <a class="nf__btn" href="<?= $ru ? '/ru/' : '/' ?>"><?= $ru ? 'На главную' : 'Bosh sahifa' ?></a>
      <a href="<?= $ru ? '/ru/usd/' : '/usd/' ?>"><?= $ru ? 'Курс доллара' : 'Dollar kursi' ?></a>
    </p>
  </main>
</body>
</html>
