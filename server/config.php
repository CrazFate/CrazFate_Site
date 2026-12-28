<?php
// Настройки сервера для таблицы лидеров «Мир CrazFate»
// Заполни свои данные и обязательно смени secret на случайную длинную строку.
return [
    'db_host'           => 'localhost',
    'db_name'           => 'crazfate',
    'db_user'           => 'crazfate',
    'db_pass'           => '',
    'db_charset'        => 'utf8mb4',

    // Google Cloud Console -> API и сервисы -> Учётные данные -> OAuth-клиент (Веб-приложение)
    'google_client_id'  => '',

    // Откуда разрешены запросы (без завершающего слэша), например https://crazfate.example
    // Если игра лежит на том же домене, можно оставить ''
    'allowed_origin'    => '',

    // Случайный секрет для подписи одноразовых токенов банок
    'secret'            => '20468ece672f39b15c732d1289ea643ff2652fca07faba05',

    // Защита от накрутки: не чаще одного события каждые N мс и не больше N в минуту
    'min_interval_ms'   => 70,
    'max_per_minute'    => 120,
    'challenge_ttl'     => 120,
];
