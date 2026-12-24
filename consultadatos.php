<?php
require_once __DIR__ . '/db.php'; // $mysqli
$usu  = $_GET['usu'] ?? '';
$pass = $_GET['pass'] ?? '';
$num  = 0;
$stmt = $mysqli->prepare('SELECT COUNT(*) FROM usuarios WHERE usuario = ? AND clave = ?');
if ($stmt) {
    $stmt->bind_param('ss', $usu, $pass);
    $stmt->execute();
    $stmt->bind_result($num);
    $stmt->fetch();
    $stmt->close();
}
echo json_encode(['estado' => $num ? $num : '0']);
