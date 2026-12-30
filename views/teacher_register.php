<?php
// teacher_register.php

// If already authenticated as a teacher, redirect directly to dashboard
if (is_logged_in() && has_role('teacher')) {
    if (ob_get_length()) {
        ob_clean();
    }
    header('Location: /teacher/dashboard');
    exit();
}

$message = '';
$showForm = true;
$redirect = trim($_GET['redirect'] ?? ($_POST['redirect'] ?? ''));
if (!empty($redirect) && (!str_starts_with($redirect, '/') || str_starts_with($redirect, '//'))) {
    $redirect = '';
}

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    validate_csrf();

    $email = strtolower(trim($_POST['email'] ?? ''));
    $normalizedPhone = normalize_kenyan_phone($_POST['mobile'] ?? '');
    $normalizedPhoneConfirm = normalize_kenyan_phone($_POST['mobile_confirm'] ?? '');
    $existing_by_email = ($email !== '') ? R::findOne('teacher', 'email = ?', [$email]) : null;
    $existing_by_phone = $normalizedPhone ? find_teacher_by_phone($normalizedPhone) : null;

    if ($email !== '' && !filter_var($email, FILTER_VALIDATE_EMAIL)) {
        $message = "Please enter a valid email address or leave the email field blank.";
        $showForm = true;
    } elseif ($existing_by_email) {
        $message = '⚠️ This email is already registered. <a href="/reset-password/teacher?email=' . urlencode($email) . '">Reset password?</a>';
        $showForm = false;
    } elseif ($existing_by_phone) {
        $message = '⚠️ This mobile number is already registered. <a href="/login/teacher">Sign in here</a> or <a href="/reset-password/teacher?tab=whatsapp&phone=' . urlencode($normalizedPhone) . '">reset password via WhatsApp</a>.';
        $showForm = false;
    } else {
        if (!isset($_POST['terms']) || $_POST['terms'] != '1') {
            $message = "You must accept the Terms and Conditions and Privacy Policy.";
            $showForm = true;
        } else {
            $pass = $_POST['password'] ?? '';
            $passConfirm = $_POST['password_confirm'] ?? '';

            if (strlen($pass) < 8) {
                $message = "Password must be at least 8 characters long.";
                $showForm = true;
            } elseif ($pass !== $passConfirm) {
                $message = "Passwords do not match. Please re-enter your password.";
                $showForm = true;
            } elseif (!$normalizedPhone) {
                $message = "Please enter a valid Kenyan mobile number starting with 07, 01, or 254 (e.g. 0712345678).";
                $showForm = true;
            } elseif ($normalizedPhone !== $normalizedPhoneConfirm) {
                $message = "Mobile numbers do not match. Please re-enter your mobile number.";
                $showForm = true;
            } else {
                // Validate TSC Number if provided
                $tscCheck = validate_tsc_number($_POST['tsc_number'] ?? '');
                if (!$tscCheck['valid']) {
                    $message = $tscCheck['error'];
                    $showForm = true;
                } else {
                    $teacher = R::dispense('teacher');

                    $teacher->name = trim($_POST['name'] ?? '');
                    $teacher->gender = $_POST['gender'] ?? '';
                    $teacher->year_of_birth = intval($_POST['year_of_birth'] ?? 0);
                    $teacher->mobile = $normalizedPhone;
                    $teacher->email = ($email !== '') ? $email : null;
                    $teacher->password = password_hash($pass, PASSWORD_DEFAULT);
                    $teacher->tsc_number = $tscCheck['formatted']; // Saved formatted digits or null
                    $teacher->years_of_experience = intval($_POST['years_of_experience'] ?? 0);

                    // Grade levels can be array of checkboxes or single selection
                    $gradeLevels = $_POST['grade_levels'] ?? [];
                    $teacher->grade_levels = is_array($gradeLevels) ? implode(', ', $gradeLevels) : trim($gradeLevels);

                    $qualification = trim($_POST['qualification'] ?? '');
                    if ($qualification === 'Other' && !empty($_POST['qualification_other'])) {
                        $qualification = trim($_POST['qualification_other']);
                    }
                    $teacher->qualification = $qualification;
                    $teacher->county = trim($_POST['county'] ?? '');
                    $teacher->country = trim($_POST['country'] ?? 'Kenya');
                    $teacher->brief_profile = trim($_POST['brief_profile'] ?? '');
                    $teacher->responsibility = trim($_POST['responsibility'] ?? ''); // Role/Responsibility
                    $teacher->status = 'available';
                    $teacher->created_at = date('Y-m-d H:i:s');

                    R::store($teacher);

                    $inviteToken = trim($_POST['invite_token'] ?? '');
                    if (!empty($inviteToken)) {
                        $invite = R::findOne('staffinvitation', 'token = ?', [$inviteToken]) ?: R::findOne('staff_invitation', 'token = ?', [$inviteToken]);
                        if ($invite && $invite->status === 'pending') {
                            $invitingSchool = R::load('school', $invite->school_id);
                            if ($invitingSchool->id) {
                                $staff = R::dispense('schoolstaff');
                                $staff->school_id = $invitingSchool->id;
                                $staff->teacher_id = $teacher->id;
                                $staff->teacher_name = $teacher->name ?: 'Teacher';
                                $staff->tsc_number = $teacher->tsc_number ?? '';
                                $staff->subjects = $teacher->teaching_subjects ?? '';
                                $staff->employment_type = $invite->employment_type ?: 'Permanent';
                                $staff->role_title = $invite->role_title ?: 'Teacher';
                                $staff->date_joined = date('Y-m-d');
                                $staff->status = 'active';
                                R::store($staff);

                                $teacher->status = 'employed';
                                $teacher->current_school = $invitingSchool->name;
                                R::store($teacher);

                                $invite->status = 'accepted';
                                $invite->accepted_at = date('Y-m-d H:i:s');
                                $invite->teacher_id = $teacher->id;
                                R::store($invite);

                                auth_login($teacher, 'teacher');
                                if (ob_get_length()) {
                                    ob_clean();
                                }
                                header("Location: /teacher/dashboard?msg=" . urlencode("Welcome! Your account is created and linked to " . $invitingSchool->name));
                                exit();
                            }
                        }
                    }

                    auth_login($teacher, 'teacher');
                    if (ob_get_length()) {
                        ob_clean();
                    }
                    $dest = !empty($redirect) ? $redirect : '/teacher/dashboard?welcome=1';
                    header("Location: $dest");
                    exit();
                }
            }
        }
    }
}

$inviteToken = trim($_GET['invite_token'] ?? ($_POST['invite_token'] ?? ''));
$prefilledEmail = trim($_GET['email'] ?? ($_POST['email'] ?? ''));
?>

<article class="card" style="max-width: 65%; margin: 2rem auto;">
    <header>
        <h2 style="text-align: center;">Free Teacher Registration</h2>
        <p style="text-align: center; margin-bottom: 0;">Connect directly with hiring schools across Kenya.</p>
    </header>

    <?php if ($message): ?>
        <div class="alert alert-<?= ($showForm ? 'warning' : 'success') ?>" style="margin: 1rem;">
            <h4><?= $message ?></h4>
        </div>
    <?php endif; ?>

    <?php if ($showForm): ?>
        <!-- Step Progress Indicator -->
        <div class="wizard-steps"
            style="display: flex; justify-content: space-around; margin: 1.5rem 1rem; border-bottom: 1px solid #e0e0e0; padding-bottom: 1rem;">
            <div id="step-tab-1" class="step-tab active"
                style="font-weight: bold; color: #007bff; display: flex; align-items: center; gap: 6px;">
                <span
                    style="display: inline-block; width: 26px; height: 26px; line-height: 26px; text-align: center; border-radius: 50%; background: #007bff; color: white;">1</span>
                <span>Account Basics</span>
            </div>
            <div id="step-tab-2" class="step-tab" style="color: #888; display: flex; align-items: center; gap: 6px;">
                <span
                    style="display: inline-block; width: 26px; height: 26px; line-height: 26px; text-align: center; border-radius: 50%; background: #ddd; color: #555;">2</span>
                <span>Teaching Profile</span>
            </div>
            <div id="step-tab-3" class="step-tab" style="color: #888; display: flex; align-items: center; gap: 6px;">
                <span
                    style="display: inline-block; width: 26px; height: 26px; line-height: 26px; text-align: center; border-radius: 50%; background: #ddd; color: #555;">3</span>
                <span>Experience & Bio</span>
            </div>
        </div>

        <form id="teacherRegForm" method="post" style="padding: 1rem;">
            <?= csrf_field() ?>
            <?php if (!empty($inviteToken)): ?>
                <input type="hidden" name="invite_token" value="<?= h($inviteToken) ?>">
                <div
                    style="background: #eff6ff; border: 1px solid #bfdbfe; color: #1e40af; padding: 10px 14px; border-radius: 6px; margin-bottom: 1.25rem; font-size: 0.85rem;">
                    <i class="fa fa-info-circle"></i> You are accepting an institution faculty appointment. Registering will
                    connect you automatically to your school.
                </div>
            <?php endif; ?>

            <!-- STEP 1: Account Basics & Personal Details -->
            <div id="step-1" class="step-section">
                <h4 style="margin-bottom: 1rem; color: #333;"><i class="fa fa-user"></i> Step 1: Personal & Account Details
                </h4>

                <label for="name">Full Name <span style="color: red;">*</span>
                    <input type="text" id="name" name="name" required>
                </label>

                <div class="grid">
                    <label for="gender">Gender <span style="color: red;">*</span>
                        <select id="gender" name="gender" required>
                            <option value="">Select Gender</option>
                            <option value="Male">Male</option>
                            <option value="Female">Female</option>
                            <option value="Other">Other</option>
                        </select>
                    </label>

                    <label for="year_of_birth">Year of Birth <span style="color: red;">*</span>
                        <input type="number" id="year_of_birth" name="year_of_birth" min="1940" max="<?= date('Y') - 18 ?>"
                            required>
                    </label>
                </div>

                <div class="grid">
                    <label for="mobile">Mobile Number (M-Pesa / WhatsApp) <span style="color: red;">*</span>
                        <input type="tel" id="mobile" name="mobile" placeholder="e.g. 0712345678" required
                            oninput="onMobileConfirmInput()">
                        <small id="err_mobile" class="field-error" style="color: #dc3545; display: none;">Please enter a
                            valid Kenyan mobile number (e.g. 0712345678 or 0112345678).</small>
                    </label>

                    <label for="mobile_confirm">Confirm Mobile Number <span style="color: red;">*</span>
                        <input type="tel" id="mobile_confirm" name="mobile_confirm" placeholder="Re-enter mobile number"
                            required oninput="onMobileConfirmInput()">
                        <div id="mobileMatchFeedback" style="margin-top: 4px; font-size: 0.76rem; display: none;">
                            <span id="mobileMatchIcon"><i class="fa fa-check-circle" style="color: #10b981;"></i></span>
                            <span id="mobileMatchText" style="color: #10b981; font-weight: 600;">Mobile numbers match</span>
                        </div>
                        <small id="err_mobile_confirm" class="field-error" style="color: #dc3545; display: none;">Mobile
                            numbers do not match.</small>
                    </label>
                </div>

                <label for="email">Email Address <small style="color: #666;">(Optional)</small>
                    <input type="email" id="email" name="email" value="<?= h($prefilledEmail) ?>"
                        placeholder="Optional — e.g. teacher@gmail.com">
                    <small id="err_email" class="field-error" style="color: #dc3545; display: none;">Please enter a valid
                        email address or leave blank.</small>
                </label>

                <div class="grid">
                    <label for="password">Create Password <span style="color: red;">*</span>
                        <div style="position: relative; display: flex; align-items: center;">
                            <input type="password" id="password" placeholder="At least 8 characters" name="password"
                                minlength="8" required
                                style="width: 100%; box-sizing: border-box; padding-right: 42px; margin: 0 !important; margin-bottom: 0 !important;"
                                oninput="onPasswordInput(this.value)">
                            <span role="button" tabindex="0" onclick="togglePasswordVisibility('password', 'eye_pass')"
                                class="password-eye-toggle" title="Show/Hide Password">
                                <i class="fa fa-eye" id="eye_pass"></i>
                            </span>
                        </div>
                        <!-- Password Strength Bar & Hints -->
                        <div id="passStrengthContainer" style="margin-top: 6px; display: none;">
                            <div
                                style="display: flex; justify-content: space-between; align-items: center; margin-bottom: 4px; font-size: 0.76rem;">
                                <span style="color: #64748b;">Strength:</span>
                                <span id="passStrengthLabel" style="font-weight: 700; color: #dc3545;">Too Weak</span>
                            </div>
                            <div
                                style="height: 5px; background: #e2e8f0; border-radius: 3px; overflow: hidden; margin-bottom: 8px;">
                                <div id="passStrengthBar"
                                    style="height: 100%; width: 0%; background: #dc3545; transition: all 0.3s ease;"></div>
                            </div>
                            <div
                                style="display: grid; grid-template-columns: 1fr 1fr; gap: 4px; font-size: 0.74rem; color: #64748b;">
                                <div id="rule_len"><i class="fa fa-circle-xmark" style="color: #cbd5e1;"></i> 8+ Characters
                                </div>
                                <div id="rule_upper"><i class="fa fa-circle-xmark" style="color: #cbd5e1;"></i> Uppercase
                                    Letter</div>
                                <div id="rule_lower"><i class="fa fa-circle-xmark" style="color: #cbd5e1;"></i> Lowercase
                                    Letter</div>
                                <div id="rule_num"><i class="fa fa-circle-xmark" style="color: #cbd5e1;"></i> Number /
                                    Symbol</div>
                            </div>
                        </div>
                        <small id="err_password" class="field-error" style="color: #dc3545; display: none;">Password must be
                            at least 8 characters.</small>
                    </label>

                    <label for="password_confirm">Confirm Password <span style="color: red;">*</span>
                        <div style="position: relative; display: flex; align-items: center;">
                            <input type="password" id="password_confirm" placeholder="Re-enter password"
                                name="password_confirm" minlength="8" required
                                style="width: 100%; box-sizing: border-box; padding-right: 42px; margin: 0 !important; margin-bottom: 0 !important;"
                                oninput="onPasswordConfirmInput(this.value)">
                            <span role="button" tabindex="0"
                                onclick="togglePasswordVisibility('password_confirm', 'eye_pass_confirm')"
                                class="password-eye-toggle" title="Show/Hide Password">
                                <i class="fa fa-eye" id="eye_pass_confirm"></i>
                            </span>
                        </div>
                        <div id="passMatchFeedback" style="margin-top: 6px; font-size: 0.76rem; display: none;">
                            <span id="passMatchIcon"><i class="fa fa-check-circle" style="color: #10b981;"></i></span> <span
                                id="passMatchText" style="color: #10b981; font-weight: 600;">Passwords match</span>
                        </div>
                        <small id="err_password_confirm" class="field-error"
                            style="color: #dc3545; display: none;">Passwords do not match.</small>
                    </label>
                </div>

                <div style="display: flex; justify-content: flex-end; margin-top: 1.5rem;">
                    <button type="button" class="primary" onclick="goToStep(2)"
                        style="width: auto; padding: 0.6rem 2rem;">Next: Teaching Profile &rarr;</button>
                </div>
            </div>

            <!-- STEP 2: Teaching Specialization & Qualifications -->
            <div id="step-2" class="step-section" style="display: none;">
                <h4 style="margin-bottom: 1rem; color: #333;"><i class="fa fa-graduation-cap"></i> Step 2: Teaching
                    Specialization</h4>

                <div class="grid">
                    <label for="county">Preferred / Current County <span style="color: red;">*</span>
                        <select id="county" name="county" required>
                            <option value="">Select County</option>
                            <?php foreach (kenyan_counties() as $c): ?>
                                <option value="<?= h($c) ?>"><?= h($c) ?></option>
                            <?php endforeach; ?>
                        </select>
                        <small id="err_county" class="field-error" style="color: #dc3545; display: none;">Please select a
                            county.</small>
                    </label>

                    <label for="qualification">Highest Academic Qualification <span style="color: red;">*</span>
                        <select id="qualification" name="qualification" onchange="toggleOtherQualification(this.value)"
                            required>
                            <option value="">Select Qualification</option>
                            <option value="Certificate in ECDE">Certificate in ECDE</option>
                            <option value="Diploma in Education">Diploma in Education</option>
                            <option value="Bachelor of Education (B.Ed)">Bachelor of Education (B.Ed)</option>
                            <option value="Bachelor's Degree (Other Fields)">Bachelor's Degree (Other Fields)</option>
                            <option value="Postgraduate Diploma in Education (PGDE)">Postgraduate Diploma in Education
                                (PGDE)</option>
                            <option value="Master's in Education (M.Ed)">Master's in Education (M.Ed)</option>
                            <option value="PhD">PhD</option>
                            <option value="Other">Other (Specify below)</option>
                        </select>
                        <small id="err_qualification" class="field-error" style="color: #dc3545; display: none;">Please
                            select your qualification.</small>
                    </label>
                </div>

                <!-- DYNAMIC OTHER QUALIFICATION INPUT -->
                <div id="other_qualification_container" style="display: none; margin-bottom: 1rem;">
                    <label for="qualification_other">Please specify your qualification <span style="color: red;">*</span>
                        <input type="text" id="qualification_other" name="qualification_other"
                            placeholder="e.g. Higher National Diploma (HND), Certified Montessori">
                    </label>
                    <small id="err_qualification_other" class="field-error" style="color: #dc3545; display: none;">Please
                        specify your qualification.</small>
                </div>

                <label>Primary Teaching Curriculum & Level <span style="color: red;">*</span>
                    <select name="grade_levels" id="grade_levels" required>
                        <option value="">Select Teaching Level</option>
                        <?php foreach (kenyan_grade_levels() as $gl): ?>
                            <option value="<?= h($gl) ?>"><?= h($gl) ?></option>
                        <?php endforeach; ?>
                    </select>
                    <small id="err_grade_levels" class="field-error" style="color: #dc3545; display: none;">Please select a
                        teaching level.</small>
                </label>

                <label for="teaching_subjects">Teaching Subjects <span style="color: red;">*</span>
                    <input type="text" id="teaching_subjects" placeholder="e.g. Mathematics / Physics, CBC All Subjects"
                        name="teaching_subjects" required>
                    <small id="err_teaching_subjects" class="field-error" style="color: #dc3545; display: none;">Please
                        enter your teaching subject(s).</small>
                </label>

                <label for="tsc_number">TSC Number <small style="color: #666;">(Optional if not yet registered)</small>
                    <input type="text" id="tsc_number" name="tsc_number">
                    <small id="err_tsc_number" class="field-error" style="color: #dc3545; display: none;">Invalid TSC
                        Number. Leave blank if not registered.</small>
                </label>

                <div style="display: flex; justify-content: space-between; margin-top: 1.5rem;">
                    <button type="button" class="secondary" onclick="goToStep(1)"
                        style="width: auto; padding: 0.6rem 1.5rem;">&larr; Back</button>
                    <button type="button" class="primary" onclick="goToStep(3)"
                        style="width: auto; padding: 0.6rem 2rem;">Next: Experience & Bio &rarr;</button>
                </div>
            </div>

            <!-- STEP 3: Experience, Roles & Final Agreement -->
            <div id="step-3" class="step-section" style="display: none;">
                <h4 style="margin-bottom: 1rem; color: #333;"><i class="fa fa-briefcase"></i> Step 3: Experience &
                    Background</h4>

                <div class="grid">
                    <label for="years_of_experience">Teaching Experience (Years) <span style="color: red;">*</span>
                        <input type="number" id="years_of_experience" placeholder="0 for fresh graduates"
                            name="years_of_experience" min="0" max="45" value="0" required>
                    </label>

                    <label for="institutions_attended">College / University Attended
                        <input type="text" id="institutions_attended" name="institutions_attended">
                    </label>
                </div>

                <label for="responsibility">Roles Held <small style="color: #666;">(Optional)</small>
                    <input type="text" id="responsibility"
                        placeholder="e.g. Head of Department, Class Teacher, Games Master, Deputy Head"
                        name="responsibility">
                </label>

                <label for="brief_profile">Professional Bio <small style="color: #666;">(Optional)</small>
                    <textarea id="brief_profile"
                        placeholder="Brief statement about your teaching philosophy and core strengths."
                        name="brief_profile" rows="3"></textarea>
                </label>

                <input type="hidden" name="country" value="Kenya">

                <label for="terms" style="text-align: left; margin-top: 1rem;">
                    <input type="checkbox" id="terms" name="terms" value="1" required>
                    I have read and agree to the <a href="#privacyPolicyModal" data-toggle="modal">Privacy Policy</a> and <a
                        href="#termsConditionsModal" data-toggle="modal">Terms & Conditions</a>
                    <small id="err_terms" class="field-error" style="color: #dc3545; display: block; display: none;">You
                        must accept the terms to register.</small>
                </label>

                <div style="display: flex; justify-content: space-between; margin-top: 1.5rem;">
                    <button type="button" class="secondary" onclick="goToStep(2)"
                        style="width: auto; padding: 0.6rem 1.5rem;">&larr; Back</button>
                    <button type="submit" id="btnSubmitTeacherReg" class="primary"
                        style="width: auto; padding: 0.6rem 2.5rem; background: #28a745; border-color: #28a745;">Complete
                        Registration</button>
                </div>
            </div>

            <p style="text-align: center; margin-top: 1.5rem;">Already registered? <a href="/login/teacher">Login here</a>
            </p>
        </form>
    <?php endif; ?>

    <script>
        function toggleOtherQualification(val) {
            const otherBox = document.getElementById('other_qualification_container');
            const otherInput = document.getElementById('qualification_other');
            if (val === 'Other') {
                otherBox.style.display = 'block';
                otherInput.required = true;
                otherInput.focus();
            } else {
                otherBox.style.display = 'none';
                otherInput.required = false;
            }
        }

        function togglePassword(inputId) {
            const input = document.getElementById(inputId || 'password');
            if (input.type === 'password') {
                input.type = 'text';
            } else {
                input.type = 'password';
            }
        }

        function setFieldError(fieldId, errorMsg) {
            const field = document.getElementById(fieldId);
            let errSpan = document.getElementById('err_' + fieldId);
            if (field) {
                field.style.borderColor = '#dc3545';
                field.style.boxShadow = '0 0 0 2px rgba(220, 53, 69, 0.2)';
            }
            if (errSpan) {
                if (errorMsg) errSpan.innerText = errorMsg;
                errSpan.style.display = 'block';
            }
        }

        function clearFieldError(fieldId) {
            const field = document.getElementById(fieldId);
            let errSpan = document.getElementById('err_' + fieldId);
            if (field) {
                field.style.borderColor = '';
                field.style.boxShadow = '';
            }
            if (errSpan) {
                errSpan.style.display = 'none';
            }
        }

        // Attach real-time clear handlers
        ['name', 'gender', 'year_of_birth', 'mobile', 'mobile_confirm', 'email', 'password', 'password_confirm', 'county', 'qualification', 'qualification_other', 'grade_levels', 'teaching_subjects', 'tsc_number'].forEach(id => {
            const el = document.getElementById(id);
            if (el) {
                el.addEventListener('input', () => clearFieldError(id));
                el.addEventListener('change', () => clearFieldError(id));
            }
        });

        function normalizeKenyanPhoneClient(val) {
            const digits = (val || '').replace(/[^0-9]/g, '');
            if (digits.length === 10 && (digits.startsWith('07') || digits.startsWith('01'))) {
                return '254' + digits.slice(1);
            }
            if (digits.length === 12 && (digits.startsWith('2547') || digits.startsWith('2541'))) {
                return digits;
            }
            if (digits.length === 9 && (digits.startsWith('7') || digits.startsWith('1'))) {
                return '254' + digits;
            }
            return null;
        }

        function onMobileConfirmInput() {
            const mobile = document.getElementById('mobile');
            const confirm = document.getElementById('mobile_confirm');
            const feedback = document.getElementById('mobileMatchFeedback');
            const icon = document.getElementById('mobileMatchIcon');
            const text = document.getElementById('mobileMatchText');
            if (!mobile || !confirm || !feedback) return;

            if (!confirm.value.trim()) {
                feedback.style.display = 'none';
                return;
            }
            feedback.style.display = 'block';
            const n1 = normalizeKenyanPhoneClient(mobile.value);
            const n2 = normalizeKenyanPhoneClient(confirm.value);
            if (n1 && n2 && n1 === n2) {
                icon.innerHTML = '<i class="fa fa-check-circle" style="color: #10b981;"></i>';
                text.innerText = 'Mobile numbers match';
                text.style.color = '#10b981';
            } else {
                icon.innerHTML = '<i class="fa fa-times-circle" style="color: #dc3545;"></i>';
                text.innerText = 'Mobile numbers do not match';
                text.style.color = '#dc3545';
            }
        }

        function goToStep(stepNumber) {
            let hasError = false;

            if (stepNumber === 2) {
                const name = document.getElementById('name');
                const gender = document.getElementById('gender');
                const yob = document.getElementById('year_of_birth');
                const mobile = document.getElementById('mobile');
                const mobileConfirm = document.getElementById('mobile_confirm');
                const email = document.getElementById('email');
                const pass = document.getElementById('password');
                const passConfirm = document.getElementById('password_confirm');

                if (!name.value.trim()) { setFieldError('name'); hasError = true; } else { clearFieldError('name'); }
                if (!gender.value) { setFieldError('gender'); hasError = true; } else { clearFieldError('gender'); }
                if (!yob.value || yob.value < 1940 || yob.value > (new Date().getFullYear() - 18)) { setFieldError('year_of_birth'); hasError = true; } else { clearFieldError('year_of_birth'); }

                // Strict Kenyan mobile check (07/01/2547/2541) + confirmation match
                const normMobile = normalizeKenyanPhoneClient(mobile.value);
                const normConfirm = normalizeKenyanPhoneClient(mobileConfirm ? mobileConfirm.value : '');
                if (!normMobile) {
                    setFieldError('mobile', 'Please enter a valid Kenyan mobile number (e.g. 0712345678 or 0112345678).');
                    hasError = true;
                } else {
                    clearFieldError('mobile');
                }
                if (!normConfirm || normMobile !== normConfirm) {
                    setFieldError('mobile_confirm', 'Mobile numbers do not match.');
                    hasError = true;
                } else {
                    clearFieldError('mobile_confirm');
                }

                if (email.value.trim() !== '' && !email.checkValidity()) { setFieldError('email'); hasError = true; } else { clearFieldError('email'); }

                if (!pass.value || pass.value.length < 8) {
                    setFieldError('password', 'Password must be at least 8 characters.');
                    hasError = true;
                } else {
                    clearFieldError('password');
                }

                if (pass.value !== passConfirm.value) {
                    setFieldError('password_confirm', 'Passwords do not match.');
                    hasError = true;
                } else {
                    clearFieldError('password_confirm');
                }

                if (hasError) return;
            } else if (stepNumber === 3) {
                const county = document.getElementById('county');
                const qualification = document.getElementById('qualification');
                const qualificationOther = document.getElementById('qualification_other');
                const gradeLevels = document.getElementById('grade_levels');
                const subjects = document.getElementById('teaching_subjects');
                const tsc = document.getElementById('tsc_number');

                if (!county.value) { setFieldError('county'); hasError = true; } else { clearFieldError('county'); }
                if (!qualification.value) { setFieldError('qualification'); hasError = true; } else { clearFieldError('qualification'); }

                if (qualification.value === 'Other' && !qualificationOther.value.trim()) {
                    setFieldError('qualification_other');
                    hasError = true;
                } else {
                    clearFieldError('qualification_other');
                }

                if (!gradeLevels.value) { setFieldError('grade_levels'); hasError = true; } else { clearFieldError('grade_levels'); }
                if (!subjects.value.trim()) { setFieldError('teaching_subjects'); hasError = true; } else { clearFieldError('teaching_subjects'); }

                // TSC Validation: If filled, MUST be 4 to 8 digits
                if (tsc.value.trim() !== '') {
                    const digits = tsc.value.replace(/[^0-9]/g, '');
                    // If contains invalid non-numeric chars or invalid digit count
                    const tscPattern = /^(TSC\/?)?\d{4,8}$/i;
                    if (!tscPattern.test(tsc.value.trim()) || digits.length < 4 || digits.length > 8) {
                        setFieldError('tsc_number', 'Invalid TSC Number .');
                        hasError = true;
                    } else {
                        clearFieldError('tsc_number');
                    }
                } else {
                    clearFieldError('tsc_number');
                }

                if (hasError) return;
            }

            // Hide all step sections
            document.querySelectorAll('.step-section').forEach(el => el.style.display = 'none');
            document.getElementById('step-' + stepNumber).style.display = 'block';

            // Update tabs styling
            for (let i = 1; i <= 3; i++) {
                const tab = document.getElementById('step-tab-' + i);
                const circle = tab.querySelector('span:first-child');
                if (i === stepNumber) {
                    tab.style.color = '#007bff';
                    tab.style.fontWeight = 'bold';
                    circle.style.background = '#007bff';
                    circle.style.color = 'white';
                } else if (i < stepNumber) {
                    tab.style.color = '#28a745';
                    tab.style.fontWeight = 'normal';
                    circle.style.background = '#28a745';
                    circle.style.color = 'white';
                    circle.innerHTML = '✓';
                } else {
                    tab.style.color = '#888';
                    tab.style.fontWeight = 'normal';
                    circle.style.background = '#ddd';
                    circle.style.color = '#555';
                    circle.innerHTML = i;
                }
            }

            window.scrollTo({ top: 0, behavior: 'smooth' });
        }

        // Prevent double form submission on fast clicking
        document.addEventListener('DOMContentLoaded', function () {
            const teacherForm = document.getElementById('teacherRegForm');
            const teacherSubmitBtn = document.getElementById('btnSubmitTeacherReg');
            if (teacherForm && teacherSubmitBtn) {
                let isSubmitting = false;
                teacherForm.addEventListener('submit', function (e) {
                    if (isSubmitting) {
                        e.preventDefault();
                        return false;
                    }
                    isSubmitting = true;
                    teacherSubmitBtn.disabled = true;
                    teacherSubmitBtn.innerHTML = '<i class="fa fa-spinner fa-spin"></i> Creating Account...';
                    teacherSubmitBtn.style.opacity = '0.75';
                    teacherSubmitBtn.style.cursor = 'not-allowed';
                });
            }
        });
    </script>

    <style>
        .password-input {
            position: relative;
            display: flex;
            align-items: center;
        }

        .password-input input[type="password"],
        .password-input input[type="text"] {
            padding-right: 30px;
            /* Space for the eye icon */
            width: 100%;
        }

        .password-toggle {
            position: absolute;
            right: 5px;
            top: 50%;
            transform: translateY(-50%);
            cursor: pointer;
            user-select: none;
        }

        /* Modal Styles */
        .modal {
            display: none;
            position: fixed;
            top: 0;
            left: 0;
            width: 100%;
            height: 100%;
            background-color: rgba(0, 0, 0, 0.5);
            z-index: 1000;
        }

        .modal-content {
            position: absolute;
            top: 50%;
            left: 50%;
            transform: translate(-50%, -50%);
            background-color: white;
            padding: 20px;
            border-radius: 5px;
            max-width: 80%;
            max-height: 80%;
            overflow: auto;
        }

        .close {
            position: absolute;
            top: 10px;
            right: 10px;
            font-size: 20px;
            cursor: pointer;
        }
    </style>

    <!-- Modals -->
    <div id="privacyPolicyModal" class="modal">
        <div class="modal-content">
            <span class="close" onclick="closeModal('privacyPolicyModal')">&times;</span>
            <?php include 'privacy_policy.php'; ?>
        </div>
    </div>

    <div id="termsConditionsModal" class="modal">
        <div class="modal-content">
            <span class="close" onclick="closeModal('termsConditionsModal')">&times;</span>
            <?php include 'terms_and_conditions.php'; ?>
        </div>
    </div>

    <script>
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

        function onPasswordInput(val) {
            const container = document.getElementById('passStrengthContainer');
            const bar = document.getElementById('passStrengthBar');
            const label = document.getElementById('passStrengthLabel');
            if (!container || !bar || !label) return;

            if (!val) {
                container.style.display = 'none';
                return;
            }
            container.style.display = 'block';

            const hasLen = val.length >= 8;
            const hasUpper = /[A-Z]/.test(val);
            const hasLower = /[a-z]/.test(val);
            const hasNumOrSpec = /[0-9!@#$%^&*()_+\-=\[\]{};':"\\|,.<>\/?]/.test(val);

            // Update checklist icons
            const updateRule = (id, valid) => {
                const el = document.getElementById(id);
                if (el) {
                    el.innerHTML = valid
                        ? '<i class="fa fa-check-circle" style="color: #10b981;"></i> ' + el.innerText.trim()
                        : '<i class="fa fa-circle-xmark" style="color: #cbd5e1;"></i> ' + el.innerText.trim();
                    el.style.color = valid ? '#0f766e' : '#64748b';
                }
            };
            updateRule('rule_len', hasLen);
            updateRule('rule_upper', hasUpper);
            updateRule('rule_lower', hasLower);
            updateRule('rule_num', hasNumOrSpec);

            // Score calculation
            let score = 0;
            if (hasLen) score += 25;
            if (hasUpper) score += 25;
            if (hasLower) score += 25;
            if (hasNumOrSpec) score += 25;

            if (score <= 25) {
                bar.style.width = '25%';
                bar.style.background = '#dc3545';
                label.innerText = 'Weak';
                label.style.color = '#dc3545';
            } else if (score <= 50) {
                bar.style.width = '50%';
                bar.style.background = '#f59e0b';
                label.innerText = 'Fair';
                label.style.color = '#f59e0b';
            } else if (score <= 75) {
                bar.style.width = '75%';
                bar.style.background = '#0ea5e9';
                label.innerText = 'Good';
                label.style.color = '#0ea5e9';
            } else {
                bar.style.width = '100%';
                bar.style.background = '#10b981';
                label.innerText = 'Strong & Secure';
                label.style.color = '#10b981';
            }

            // Also revalidate confirmation if confirm has value
            const passConfirm = document.getElementById('password_confirm');
            if (passConfirm && passConfirm.value) {
                onPasswordConfirmInput(passConfirm.value);
            }
        }

        function onPasswordConfirmInput(val) {
            const pass = document.getElementById('password');
            const feedback = document.getElementById('passMatchFeedback');
            const icon = document.getElementById('passMatchIcon');
            const text = document.getElementById('passMatchText');
            if (!feedback || !pass) return;

            if (!val) {
                feedback.style.display = 'none';
                return;
            }
            feedback.style.display = 'block';

            if (pass.value === val) {
                icon.innerHTML = '<i class="fa fa-check-circle" style="color: #10b981;"></i>';
                text.innerText = 'Passwords match';
                text.style.color = '#10b981';
            } else {
                icon.innerHTML = '<i class="fa fa-times-circle" style="color: #dc3545;"></i>';
                text.innerText = 'Passwords do not match';
                text.style.color = '#dc3545';
            }
        }

        // Modal Functions
        function openModal(modalId) {
            document.getElementById(modalId).style.display = "block";
        }

        function closeModal(modalId) {
            document.getElementById(modalId).style.display = "none";
        }

        // Event listeners for modal links
        document.querySelector('a[href="#privacyPolicyModal"]')?.addEventListener('click', function (event) {
            event.preventDefault();
            openModal('privacyPolicyModal');
        });

        document.querySelector('a[href="#termsConditionsModal"]')?.addEventListener('click', function (event) {
            event.preventDefault();
            openModal('termsConditionsModal');
        });

        // Close modal if clicked outside the content
        window.onclick = function (event) {
            if (event.target.classList.contains('modal')) {
                event.target.style.display = "none";
            }
        }
    </script>
</article>