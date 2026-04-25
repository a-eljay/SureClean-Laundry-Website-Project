<?php
// ===== SECTION: Page Setup and Access Control =====
session_start();
session_destroy();

header("Location: index.php");
exit();