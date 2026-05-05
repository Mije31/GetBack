<?php // Database configuration file

date_default_timezone_set('Africa/Lagos');

require_once __DIR__ . '/vendor/autoload.php'; // Ensure you have the autoload file for any libraries you use

$dotenv = Dotenv\Dotenv::createImmutable(__DIR__);
$dotenv->load();

$dbusername = $_ENV['dbusername'] ?? getenv('dbusername');
$dbpassword = $_ENV['dbpassword'] ?? getenv('dbpassword');
$dbname     = $_ENV['dbname']     ?? getenv('dbname');

$host     = "localhost";
$username = $dbusername;
$password = $dbpassword;
$dbname   = $dbname;

// Create connection (mysqli — used by the rest of your site)
$conn = new mysqli($host, $username, $password, $dbname);

// Check connection
if ($conn->connect_error) {
    die("Connection failed: " . $conn->connect_error);
}

$conn->query("SET time_zone = '+01:00'");

