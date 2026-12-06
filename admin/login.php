<?php
// Moved: one login for everyone
header('Location: ../login?next=' . urlencode(dirname($_SERVER['SCRIPT_NAME']) . '/'));
