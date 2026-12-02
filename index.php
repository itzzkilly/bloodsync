<?php
session_start();

// BUGFIX: this always redirected an existing session to the Guimaras
// dashboard, regardless of the logged-in user's actual role. A donor or
// hospital account (or the Iloilo chapter account) revisiting index.php
// would be bounced to a dashboard they're not authorized to view.
if (isset($_SESSION['username'])) {
    $role = $_SESSION['role'] ?? '';
    if ($role === 'prc_admin') {
        header("Location: dashboards/prc_admin.php");
    } elseif ($role === 'hospital') {
        header("Location: dashboards/hospital.php");
    } elseif ($role === 'chapter' && strtolower($_SESSION['username']) === 'guimaras') {
        header("Location: dashboards/guimaras.php");
    } elseif ($role === 'chapter') {
        header("Location: dashboards/iloilo.php");
    } else {
        header("Location: dashboards/donor.php");
    }
    exit();
}

$login_error = $_SESSION['login_error'] ?? '';
unset($_SESSION['login_error']);
?>






<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>BloodSync Login</title>
    <link rel="stylesheet" href="assets/css/style.css?v=<?php echo (int) filemtime(__DIR__ . '/assets/css/style.css'); ?>">
</head>
<body>

<div class="container">
    <aside class="left-panel" aria-label="BloodSync information">
        <div class="left-content">
            <div class="logo-circle">
                <img src="assets/images/logo.png" alt="BloodSync Logo">
            </div>
            <h2>Connecting Lives<br>Through Blood.</h2>
        </div>
    </aside>

    <main class="right-panel" id="main-content" tabindex="-1">
        <h1>Welcome to BloodSync!</h1>
        <p class="subtitle">Ready to respond when lives need blood?</p>

        <form class="login-form" action="login.php" method="POST">
            <?php if ($login_error !== ''): ?>
                <div class="login-error" role="alert" aria-live="assertive"><?php echo htmlspecialchars($login_error, ENT_QUOTES, 'UTF-8'); ?></div>
            <?php endif; ?>
            <p class="label" id="loginInstructions">Enter your username and password to sign in.</p>

            <div class="login-field">
                <label for="username">Username</label>
                <div class="login-input username-input">
                    <input id="username" type="text" name="username" required autocomplete="username" aria-describedby="loginInstructions">
                </div>
            </div>

            <div class="login-field">
                <label for="password">Password</label>
                <div class="login-input password-input">
                    <input id="password" type="password" name="password" required autocomplete="current-password" aria-describedby="loginInstructions">
                    <button class="password-toggle" type="button" aria-controls="password" aria-pressed="false">Show</button>
                </div>
            </div>

            <button type="submit" class="login-btn">Login</button>

            <a href="forgot_password.php" class="forgot">Forgot your password?</a>
        </form>
    </main>
</div>

<script>
    const passwordInput = document.getElementById('password');
    const passwordToggle = document.querySelector('.password-toggle');

    passwordToggle.addEventListener('click', () => {
        const isVisible = passwordInput.type === 'text';
        passwordInput.type = isVisible ? 'password' : 'text';
        passwordToggle.textContent = isVisible ? 'Show' : 'Hide';
        passwordToggle.setAttribute('aria-pressed', String(!isVisible));
    });
</script>

</body>
</html>
