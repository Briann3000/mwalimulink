<?php
// views/reset_teacher_password.php - Secure Password Reset for Teachers (WhatsApp & Email)

$message = '';
$msgType = 'info';
$supportWa = function_exists('support_whatsapp_number') ? support_whatsapp_number() : '254752987578';

// Process password reset submission (supports token + teacher_id OR token + email)
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['token']) && (isset($_POST['email']) || isset($_POST['teacher_id']))) {
    validate_csrf();
    $token = trim($_POST['token'] ?? '');
    $teacherId = intval($_POST['teacher_id'] ?? 0);
    $email = strtolower(trim($_POST['email'] ?? ''));
    $new_password = $_POST['new_password'] ?? '';
    $confirm_password = $_POST['confirm_password'] ?? '';

    if ($teacherId <= 0 && !filter_var($email, FILTER_VALIDATE_EMAIL)) {
        $message = "Invalid password reset request. Please request a new reset link.";
        $msgType = 'error';
    } elseif (strlen($new_password) < 8) {
        $message = "Password must be at least 8 characters long.";
        $msgType = 'error';
    } elseif ($new_password !== $confirm_password) {
        $message = "Passwords do not match. Please re-enter.";
        $msgType = 'error';
    } else {
        $nowStr = date('Y-m-d H:i:s');
        if ($teacherId > 0) {
            $teacher = R::findOne('teacher', 'id = ? AND reset_token = ? AND reset_expiry > ?', [$teacherId, $token, $nowStr]);
        } else {
            $teacher = R::findOne('teacher', 'email = ? AND reset_token = ? AND reset_expiry > ?', [$email, $token, $nowStr]);
        }

        if (!$teacher) {
            $message = "This password reset link is invalid or has expired. Please request a new one.";
            $msgType = 'error';
        } else {
            // Hash new password and clear token
            $teacher->password = password_hash($new_password, PASSWORD_DEFAULT);
            $teacher->reset_token = null;
            $teacher->reset_expiry = null;
            R::store($teacher);

            $message = "Your password has been reset successfully! <a href='/login/teacher' style='color: #0f766e; font-weight: 700;'>Click here to Login</a>";
            $msgType = 'success';
        }
    }
} elseif (isset($_GET['email']) && !isset($_GET['token'])) {
    // Generate token and send email
    $email = strtolower(trim($_GET['email'] ?? ''));

    if (!filter_var($email, FILTER_VALIDATE_EMAIL)) {
        $message = "Please enter a valid email address.";
        $msgType = 'error';
    } else {
        $teacher = R::findOne('teacher', 'email = ?', [$email]);

        if (!$teacher) {
            // Friendly message without leaking user existence
            $message = "If that email is registered as a teacher account, a secure password reset link has been dispatched to your inbox.";
            $msgType = 'info';
        } else {
            $token = bin2hex(random_bytes(32));
            $expiry_time = date('Y-m-d H:i:s', time() + 3600);

            $teacher->reset_token = $token;
            $teacher->reset_expiry = $expiry_time;
            R::store($teacher);

            $appUrl = rtrim(env('APP_URL', 'https://mwalimu.info'), '/');
            $reset_link = "{$appUrl}/reset-password/teacher?token=" . $token . "&email=" . urlencode($email);

            $subject = "Reset Your MwalimuLink Teacher Password";
            $teacherName = $teacher->name ?: 'Teacher';
            $htmlBody = "
            <div style=\"font-family: -apple-system, BlinkMacSystemFont, 'Segoe UI', Roboto, Helvetica, Arial, sans-serif; max-width: 600px; margin: 0 auto; background: #ffffff; border: 1px solid #e2e8f0; border-radius: 10px; overflow: hidden;\">
                <div style=\"background: #0f766e; padding: 24px 30px; text-align: center;\">
                    <h1 style=\"color: #ffffff; margin: 0; font-size: 1.4rem; font-weight: 700;\">MwalimuLink</h1>
                    <p style=\"color: #ccfbf1; margin: 4px 0 0; font-size: 0.85rem;\">Teacher Security & Account Access</p>
                </div>
                <div style=\"padding: 30px;\">
                    <h2 style=\"color: #0f172a; font-size: 1.25rem; margin: 0 0 14px;\">Hello " . htmlspecialchars($teacherName) . ",</h2>
                    <p style=\"color: #334155; font-size: 0.95rem; line-height: 1.6; margin: 0 0 16px;\">
                        We received a request to reset your password for your MwalimuLink Teacher account. Click the button below to choose a new password:
                    </p>
                    <div style=\"text-align: center; margin: 28px 0;\">
                        <a href=\"{$reset_link}\" style=\"display: inline-block; background: #0f766e; color: #ffffff !important; font-weight: 700; font-size: 0.95rem; padding: 12px 28px; border-radius: 6px; text-decoration: none; box-shadow: 0 2px 4px rgba(15,118,110,0.2);\">
                            Reset Teacher Password →
                        </a>
                    </div>
                    <p style=\"color: #64748b; font-size: 0.85rem; line-height: 1.5; margin: 20px 0 0;\">
                        This link is valid for <strong>1 hour</strong>. If you did not make this request, your account remains secure and you can safely ignore this email.
                    </p>
                </div>
                <div style=\"background: #f8fafc; border-top: 1px solid #e2e8f0; padding: 14px 30px; text-align: center; font-size: 0.75rem; color: #94a3b8;\">
                    <p style=\"margin: 0;\">MwalimuLink Support &bull; Nairobi, Kenya</p>
                </div>
            </div>";

            if (send_system_email($teacher->email, $teacher->name, $subject, $htmlBody)) {
                $message = "A password reset link has been dispatched to <strong>" . htmlspecialchars($email) . "</strong>. Please check your inbox or spam folder.";
                $msgType = 'success';
            } else {
                $message = "We encountered a temporary issue sending your email. Please try again or request a reset via WhatsApp.";
                $msgType = 'error';
            }
        }
    }
}

$hasToken = isset($_GET['token']) && (!empty($_GET['email']) || !empty($_GET['id']));
$activeTab = (($_GET['tab'] ?? '') === 'email' || (isset($_GET['email']) && !isset($_GET['phone']))) ? 'email' : 'whatsapp';
$prefillPhone = trim($_GET['phone'] ?? '');
?>

<div class="container" style="max-width: 480px; margin: 3rem auto 4rem; padding: 0 1rem;">
    <div style="background: white; border: 1px solid #e2e8f0; border-radius: 12px; padding: 2.25rem; box-shadow: 0 4px 20px rgba(0,0,0,0.04);">
        
        <div style="text-align: center; margin-bottom: 1.75rem;">
            <div style="width: 54px; height: 54px; border-radius: 50%; background: #f0fdfa; color: #0f766e; display: inline-flex; align-items: center; justify-content: center; font-size: 1.4rem; margin-bottom: 0.75rem; border: 1px solid #ccfbf1;">
                <i class="fa fa-key"></i>
            </div>
            <h2 style="margin: 0 0 6px; font-size: 1.45rem; color: #0f172a; font-weight: 800;">
                <?= $hasToken ? 'Set New Teacher Password' : 'Reset Teacher Password' ?>
            </h2>
            <p style="margin: 0; font-size: 0.88rem; color: #64748b;">
                <?= $hasToken ? 'Enter and confirm your new secure password.' : 'Reset your password via WhatsApp or your registered email address.' ?>
            </p>
        </div>

        <?php if ($message): ?>
            <div style="padding: 14px 16px; border-radius: 8px; margin-bottom: 1.5rem; font-size: 0.88rem; line-height: 1.5; display: flex; align-items: flex-start; gap: 10px; background: <?= $msgType === 'success' ? '#f0fdf4; border: 1px solid #bbf7d0; color: #166534;' : ($msgType === 'error' ? '#fee2e2; border: 1px solid #fca5a5; color: #991b1b;' : '#f0fdfa; border: 1px solid #99f6e4; color: #0f766e;') ?>">
                <i class="fa <?= $msgType === 'success' ? 'fa-check-circle' : ($msgType === 'error' ? 'fa-exclamation-circle' : 'fa-info-circle') ?>" style="margin-top: 2px;"></i>
                <div><?= $message ?></div>
            </div>
        <?php endif; ?>

        <?php if ($hasToken && $msgType !== 'success'): ?>
            <!-- Set New Password Form -->
            <form method="POST" action="/reset-password/teacher">
                <?= csrf_field() ?>
                <input type="hidden" name="token" value="<?= htmlspecialchars($_GET['token']) ?>">
                <?php if (!empty($_GET['id'])): ?>
                    <input type="hidden" name="teacher_id" value="<?= intval($_GET['id']) ?>">
                <?php else: ?>
                    <input type="hidden" name="email" value="<?= htmlspecialchars($_GET['email']) ?>">
                <?php endif; ?>

                <div style="margin-bottom: 1.25rem;">
                    <label for="new_password" style="display: block; font-size: 0.82rem; font-weight: 700; color: #334155; margin-bottom: 6px;">New Password</label>
                    <div style="position: relative; display: flex; align-items: center;">
                        <input type="password" id="new_password" name="new_password" placeholder="At least 8 characters" minlength="8" required style="width: 100%; box-sizing: border-box; height: 44px; margin: 0 !important; margin-bottom: 0 !important; background: #ffffff; padding: 0 42px 0 12px; border: 1px solid #cbd5e1; border-radius: 6px; font-size: 0.92rem;" oninput="onResetPassInput(this.value)">
                        <span role="button" tabindex="0" onclick="togglePasswordVisibility('new_password', 'eye_reset_1')" class="password-eye-toggle" title="Show/Hide Password">
                            <i class="fa fa-eye" id="eye_reset_1"></i>
                        </span>
                    </div>

                    <div id="resetStrengthContainer" style="margin-top: 6px; display: none;">
                        <div style="display: flex; justify-content: space-between; align-items: center; margin-bottom: 4px; font-size: 0.76rem;">
                            <span style="color: #64748b;">Strength:</span>
                            <span id="resetStrengthLabel" style="font-weight: 700; color: #dc3545;">Weak</span>
                        </div>
                        <div style="height: 5px; background: #e2e8f0; border-radius: 3px; overflow: hidden;">
                            <div id="resetStrengthBar" style="height: 100%; width: 0%; background: #dc3545; transition: all 0.3s ease;"></div>
                        </div>
                    </div>
                </div>

                <div style="margin-bottom: 1.5rem;">
                    <label for="confirm_password" style="display: block; font-size: 0.82rem; font-weight: 700; color: #334155; margin-bottom: 6px;">Confirm New Password</label>
                    <div style="position: relative; display: flex; align-items: center;">
                        <input type="password" id="confirm_password" name="confirm_password" placeholder="Re-enter new password" minlength="8" required style="width: 100%; box-sizing: border-box; height: 44px; margin: 0 !important; margin-bottom: 0 !important; background: #ffffff; padding: 0 42px 0 12px; border: 1px solid #cbd5e1; border-radius: 6px; font-size: 0.92rem;" oninput="onResetConfirmInput(this.value)">
                        <span role="button" tabindex="0" onclick="togglePasswordVisibility('confirm_password', 'eye_reset_2')" class="password-eye-toggle" title="Show/Hide Password">
                            <i class="fa fa-eye" id="eye_reset_2"></i>
                        </span>
                    </div>
                    <div id="resetMatchFeedback" style="margin-top: 6px; font-size: 0.76rem; display: none;">
                        <span id="resetMatchIcon"><i class="fa fa-check-circle" style="color: #10b981;"></i></span> <span id="resetMatchText" style="color: #10b981; font-weight: 600;">Passwords match</span>
                    </div>
                </div>

                <button type="submit" class="btn-primary" style="width: 100%; height: 46px; font-size: 0.95rem; font-weight: 700; border-radius: 6px; display: flex; align-items: center; justify-content: center; gap: 8px;">
                    <i class="fa fa-lock"></i> Update Password & Sign In
                </button>
            </form>
        <?php elseif (!$hasToken): ?>
            <!-- Reset Method Tabs -->
            <div style="display: grid; grid-template-columns: 1fr 1fr; gap: 8px; margin-bottom: 1.5rem; background: #f1f5f9; padding: 4px; border-radius: 8px;">
                <button type="button" id="tabBtnWhatsapp" onclick="switchResetTab('whatsapp')" style="padding: 9px 12px; border: none; border-radius: 6px; font-size: 0.85rem; font-weight: 700; cursor: pointer; display: flex; align-items: center; justify-content: center; gap: 6px; <?= $activeTab === 'whatsapp' ? 'background: #ffffff; color: #0f766e; box-shadow: 0 1px 3px rgba(0,0,0,0.08);' : 'background: transparent; color: #64748b;' ?>">
                    <i class="fa-brands fa-whatsapp"></i> WhatsApp
                </button>
                <button type="button" id="tabBtnEmail" onclick="switchResetTab('email')" style="padding: 9px 12px; border: none; border-radius: 6px; font-size: 0.85rem; font-weight: 700; cursor: pointer; display: flex; align-items: center; justify-content: center; gap: 6px; <?= $activeTab === 'email' ? 'background: #ffffff; color: #0f766e; box-shadow: 0 1px 3px rgba(0,0,0,0.08);' : 'background: transparent; color: #64748b;' ?>">
                    <i class="fa fa-envelope"></i> Email
                </button>
            </div>

            <!-- WhatsApp Reset Panel -->
            <div id="resetPanelWhatsapp" style="display: <?= $activeTab === 'whatsapp' ? 'block' : 'none' ?>;">
                <div style="background: #f0fdf4; border: 1px solid #bbf7d0; color: #166534; padding: 11px 14px; border-radius: 8px; font-size: 0.83rem; line-height: 1.5; margin-bottom: 1.25rem;">
                    Enter your registered phone number below and tap the button to message MwalimuLink Support on WhatsApp. We will reply with a secure 1-hour password reset link.
                </div>

                <div style="margin-bottom: 1.25rem;">
                    <label for="wa_phone" style="display: block; font-size: 0.82rem; font-weight: 700; color: #334155; margin-bottom: 6px;">Registered Phone Number</label>
                    <input type="tel" id="wa_phone" value="<?= htmlspecialchars($prefillPhone) ?>" placeholder="e.g. 0712345678" style="width: 100%; box-sizing: border-box; height: 44px; margin: 0; background: #ffffff; padding: 0 12px; border: 1px solid #cbd5e1; border-radius: 6px; font-size: 0.92rem;">
                    <small id="waPhoneError" style="color: #dc3545; font-size: 0.78rem; display: none; margin-top: 4px;">Please enter a valid Kenyan phone number (e.g. 0712345678).</small>
                </div>

                <button type="button" onclick="openWhatsAppReset()" style="width: 100%; height: 46px; font-size: 0.95rem; font-weight: 700; border-radius: 6px; border: none; background: #16a34a; color: #ffffff; cursor: pointer; display: flex; align-items: center; justify-content: center; gap: 8px;">
                    <i class="fa-brands fa-whatsapp" style="font-size: 1.15rem;"></i> Request Reset on WhatsApp
                </button>
            </div>

            <!-- Request Reset Email Form -->
            <div id="resetPanelEmail" style="display: <?= $activeTab === 'email' ? 'block' : 'none' ?>;">
                <form method="GET" action="/reset-password/teacher">
                    <div style="margin-bottom: 1.25rem;">
                        <label for="email" style="display: block; font-size: 0.82rem; font-weight: 700; color: #334155; margin-bottom: 6px;">Registered Teacher Email</label>
                        <input type="email" id="email" name="email" value="<?= htmlspecialchars($_GET['email'] ?? '') ?>" placeholder="e.g. teacher@gmail.com" required style="width: 100%; box-sizing: border-box; height: 44px; margin: 0; background: #ffffff; padding: 0 12px; border: 1px solid #cbd5e1; border-radius: 6px; font-size: 0.92rem;">
                    </div>

                    <button type="submit" class="btn-primary" style="width: 100%; height: 46px; font-size: 0.95rem; font-weight: 700; border-radius: 6px; display: flex; align-items: center; justify-content: center; gap: 8px;">
                        <i class="fa fa-paper-plane"></i> Send Password Reset Link
                    </button>
                </form>
            </div>
        <?php endif; ?>

        <div style="margin-top: 1.75rem; padding-top: 1.25rem; border-top: 1px solid #f1f5f9; text-align: center; font-size: 0.85rem; color: #64748b;">
            Remembered your password? <a href="/login/teacher" style="color: #0f766e; font-weight: 700;">Back to Teacher Login &rarr;</a>
        </div>
    </div>
</div>

<script>
    function switchResetTab(tab) {
        const waPanel = document.getElementById('resetPanelWhatsapp');
        const emailPanel = document.getElementById('resetPanelEmail');
        const waBtn = document.getElementById('tabBtnWhatsapp');
        const emailBtn = document.getElementById('tabBtnEmail');
        if (!waPanel || !emailPanel) return;

        const activeStyle = 'padding: 9px 12px; border: none; border-radius: 6px; font-size: 0.85rem; font-weight: 700; cursor: pointer; display: flex; align-items: center; justify-content: center; gap: 6px; background: #ffffff; color: #0f766e; box-shadow: 0 1px 3px rgba(0,0,0,0.08);';
        const inactiveStyle = 'padding: 9px 12px; border: none; border-radius: 6px; font-size: 0.85rem; font-weight: 700; cursor: pointer; display: flex; align-items: center; justify-content: center; gap: 6px; background: transparent; color: #64748b;';

        if (tab === 'whatsapp') {
            waPanel.style.display = 'block';
            emailPanel.style.display = 'none';
            waBtn.setAttribute('style', activeStyle);
            emailBtn.setAttribute('style', inactiveStyle);
        } else {
            waPanel.style.display = 'none';
            emailPanel.style.display = 'block';
            waBtn.setAttribute('style', inactiveStyle);
            emailBtn.setAttribute('style', activeStyle);
        }
    }

    function openWhatsAppReset() {
        const input = document.getElementById('wa_phone');
        const err = document.getElementById('waPhoneError');
        if (!input) return;
        const raw = input.value.trim();
        const digits = raw.replace(/[^0-9]/g, '');
        if (!digits || (digits.length !== 9 && digits.length !== 10 && digits.length !== 12)) {
            if (err) err.style.display = 'block';
            input.style.borderColor = '#dc3545';
            input.focus();
            return;
        }
        if (err) err.style.display = 'none';
        input.style.borderColor = '#cbd5e1';

        const supportNum = <?= json_encode($supportWa) ?>;
        const text = "Hello MwalimuLink Support, please help me reset my teacher account password. My registered phone number is " + raw + ".";
        window.open("https://wa.me/" + supportNum + "?text=" + encodeURIComponent(text), "_blank", "noopener,noreferrer");
    }

    function togglePasswordVisibility(inputId, iconId) {
        const input = document.getElementById(inputId);
        const icon = document.getElementById(iconId);
        if (input && icon) {
            if (input.type === 'password') {
                input.type = 'text';
                icon.classList.remove('fa-eye');
                icon.classList.add('fa-eye-slash');
            } else {
                input.type = 'password';
                icon.classList.remove('fa-eye-slash');
                icon.classList.add('fa-eye');
            }
        }
    }

    function onResetPassInput(val) {
        const container = document.getElementById('resetStrengthContainer');
        const bar = document.getElementById('resetStrengthBar');
        const label = document.getElementById('resetStrengthLabel');
        if (!container || !bar || !label) return;

        if (!val) { container.style.display = 'none'; return; }
        container.style.display = 'block';

        let score = 0;
        if (val.length >= 8) score += 25;
        if (/[A-Z]/.test(val)) score += 25;
        if (/[a-z]/.test(val)) score += 25;
        if (/[0-9!@#$%^&*()_+\-=\[\]{};':"\\|,.<>\/?]/.test(val)) score += 25;

        if (score <= 25) {
            bar.style.width = '25%'; bar.style.background = '#dc3545';
            label.innerText = 'Weak'; label.style.color = '#dc3545';
        } else if (score <= 50) {
            bar.style.width = '50%'; bar.style.background = '#f59e0b';
            label.innerText = 'Fair'; label.style.color = '#f59e0b';
        } else if (score <= 75) {
            bar.style.width = '75%'; bar.style.background = '#0ea5e9';
            label.innerText = 'Good'; label.style.color = '#0ea5e9';
        } else {
            bar.style.width = '100%'; bar.style.background = '#10b981';
            label.innerText = 'Strong & Secure'; label.style.color = '#10b981';
        }
    }

    function onResetConfirmInput(val) {
        const pass = document.getElementById('new_password');
        const feedback = document.getElementById('resetMatchFeedback');
        const icon = document.getElementById('resetMatchIcon');
        const text = document.getElementById('resetMatchText');
        if (!feedback || !pass) return;

        if (!val) { feedback.style.display = 'none'; return; }
        feedback.style.display = 'block';

        if (pass.value === val) {
            icon.innerHTML = '<i class="fa fa-check-circle" style="color: #10b981;"></i>';
            text.innerText = 'Passwords match'; text.style.color = '#10b981';
        } else {
            icon.innerHTML = '<i class="fa fa-times-circle" style="color: #dc3545;"></i>';
            text.innerText = 'Passwords do not match'; text.style.color = '#dc3545';
        }
    }
</script>
