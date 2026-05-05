<?php
session_start();
include "config.php";

if (isset($_SESSION['user_id'])) {
    $userId = (int)$_SESSION['user_id'];
    
    // Mark user as offline
    $st = $conn->prepare("DELETE FROM user_online WHERE user_id = ?");
    $st->bind_param("i", $userId);
    $st->execute();
    $st->close();

session_destroy();
}
header('Location: index.php');
exit;