<?php
// Moved to ../logout.php
header('Location: ../logout' . (isset($_GET['t']) ? '/t/' . rawurlencode((string)$_GET['t']) : ''));
