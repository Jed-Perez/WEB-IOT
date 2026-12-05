<section id="login">
    <div class="hero">
        <div class="brand-row"><a class="brand" href="<?= e(url()) ?>">GreenPulse</a></div>
        <div>
            <h1>One more step to get growing.</h1>
            <p>Verify your email address to finish creating your farm account.</p>
        </div>
        <div class="chips"><span class="chip">Secure <b>registration</b></span></div>
    </div>
    <div class="formwrap">
        <form method="post" action="<?= e(url('verify-email')) ?>">
            <input type="hidden" name="csrf_token" value="<?= e(csrf_token()) ?>">
            <button class="btn btn-light btn-sm theme-toggle" type="button" data-theme-toggle aria-label="Switch to dark mode">Dark mode</button>
            <h2>Verify your email</h2>
            <?php if ($codeSent): ?>
                <p class="sub">We sent a 6-digit code to <strong><?= e($email) ?></strong>. Check your inbox and spam folder. Enter it here within 10 minutes.</p>
            <?php else: ?>
                <p class="sub">Request a verification code for <strong><?= e($email) ?></strong> to continue.</p>
            <?php endif; ?>
            <?php if ($error !== ''): ?><div class="err" role="alert"><?= e($error) ?></div><?php endif; ?>
            <label for="code">6-digit verification code
                <input class="form-control" id="code" name="code" type="text" inputmode="numeric" pattern="[0-9]{6}" maxlength="6" autocomplete="one-time-code" required>
            </label>
            <button class="btn btn-success w-100" type="submit">Verify email and create account</button>
            <button class="btn btn-outline-success w-100" type="submit" formaction="<?= e(url('resend-verification')) ?>" formnovalidate>Resend code</button>
            <p class="sub">Use the newest code in this browser. Staff accounts also need administrator approval before sign-in.</p>
            <p class="auth-link"><a href="<?= e(url('register')) ?>">Use a different email</a> · <a href="<?= e(url('login')) ?>">Back to sign in</a></p>
        </form>
    </div>
</section>
