<?php
// ===== SECTION: Page Setup and Access Control =====
ob_start();
session_start();



$conn = new mysqli("localhost", "root", "", "laundry_hub");

$success = false;
$loginError = "";

if(isset($_SESSION['login_error'])) {
    $loginError = $_SESSION['login_error'];
    unset($_SESSION['login_error']); // remove after use
}


// AJAX CHECK LOGIN PHONE
// ===== SECTION: Form and AJAX Actions =====
if(isset($_POST['check_login_phone'])) {
    $phone = $_POST['phone'];

    $check = "SELECT * FROM users WHERE phone_number='$phone'";
    $result = $conn->query($check);

    if($result->num_rows > 0) {
        echo "found";
    } else {
        echo "not_found";
    }
    exit();
}

// AJAX CHECK PHONE
if(isset($_POST['check_phone'])) {
    $phone = $_POST['phone'];

    $check = "SELECT * FROM users WHERE phone_number='$phone'";
    $result = $conn->query($check);

    if($result->num_rows > 0) {
        echo "exists";
    } else {
        echo "available";
    }
    exit();
}

// LOGIN
if($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['login'])) {

    $phone = $_POST['phone'];
    $password = $_POST['password'];

    $sql = "SELECT * FROM users WHERE phone_number='$phone'";
    $result = $conn->query($sql);

    if($result->num_rows > 0) {

        $user = $result->fetch_assoc(); 

        if(password_verify($password, $user['password'])) {

            $lastLoginColumn = $conn->query("SHOW COLUMNS FROM users LIKE 'last_login'");
            if(!$lastLoginColumn || $lastLoginColumn->num_rows === 0) {
                $conn->query("ALTER TABLE users ADD COLUMN last_login DATETIME NULL");
            }
            $conn->query("UPDATE users SET last_login = NOW() WHERE user_id = " . (int)$user['user_id']);

            $_SESSION['user_id'] = $user['user_id'];
            $_SESSION['name'] = $user['name'];
            $_SESSION['role'] = $user['role']; // ⭐ ADD THIS

            // 🔀 REDIRECT BASED ON ROLE
            if($user['role'] === 'ADMIN') {
                header("Location: admin_dashboard.php");
            } else {
                header("Location: customer_dashboard.php");
            }
            exit();

        } else {
            $_SESSION['login_error'] = "Incorrect password ";
        }

    } else {
        $_SESSION['login_error'] = "User not found ";
    }

    // 🚨 THIS IS THE KEY FIX
    header("Location: index.php");
    exit();
}

// SIGNUP
if(isset($_POST['signup'])) {

    $name = $_POST['name'];
    $phone = $_POST['phone'];
    $password = $_POST['password'];
    $confirm = $_POST['confirm_password'];

    // ✅ PHONE VALIDATION
    if(!preg_match('/^\d{11}$/', $phone)) {
        echo "<script>showMessage('Phone must be exactly 11 digits ');</script>";
        exit();
    }

    // ✅ PASSWORD LENGTH
    if(strlen($password) < 8) {
        echo "<script>showMessage('Password must be at least 8 characters ');</script>";
        exit();
    }

    // ✅ PASSWORD MATCH
    if($password !== $confirm) {
        echo "<script>showMessage('Passwords do not match ');</script>";
        exit();
    }

    // HASH AFTER validation
    $hashedPassword = password_hash($password, PASSWORD_DEFAULT);

    // CHECK PHONE EXISTS
    $check = "SELECT * FROM users WHERE phone_number='$phone'";
    $result = $conn->query($check);

    if($result->num_rows > 0) {
        echo "<script>showMessage('Phone number already exists ');</script>";
    } else {

        $query = "INSERT INTO users (name, phone_number, password)
                  VALUES ('$name', '$phone', '$hashedPassword')";

        if($conn->query($query)) {
            $success = true;
        } else {
            echo "<script>showMessage('Error creating account');</script>";
        }
    }
}

ob_end_flush();
// ===== SECTION: Page Data and HTML Output =====
?>

<!DOCTYPE html>
<html lang="en">
<head>
<meta charset="UTF-8">
<meta name="viewport" content="width=device-width, initial-scale=1.0">
<title>SureClean Laundry Hub</title>

<!-- CONNECTED CSS -->
<link rel="stylesheet" href="assets/css/style.css">

</head>

<body>

<!-- HOME SECTION -->
<div id="home" class="bg">

    <img src="assets/images/logo.png" class="logo">

    <!-- LEFT NAV -->
    <div class="nav-left">
        <a href="#home">Home</a>
        <a href="#services">Services</a>
        <a href="#about">About</a>
    </div>

    <!-- RIGHT NAV -->
    <div class="nav-right">
        <a href="#reviews">Reviews</a>
        <a href="#contact">Contact</a>
    </div>

    <div class="auth-buttons">
        <button class="btn btn-primary" onclick="openPopup('login')">Log In</button>
        <button class="btn" onclick="openPopup('signup')">Sign Up</button>
    </div>

    <!-- HERO -->
    <div class="hero">
        <h2><strong>We Wash, You Relax - Or, You Wash, We Relax!</strong></h2>
        <p>
            Full service or self-service, we’ve got you covered for whatever level
            of laundry commitment you’re up for.
        </p>

        <button onclick="window.open('https://www.bing.com/maps/search?v=2&pc=FACEBK&mid=8100&mkt=en-GB&fbclid=IwY2xjawRZLFJleHRuA2FlbQIxMABicmlkETE1cGkwNlVnOGI2NWpCWnc1c3J0YwZhcHBfaWQQMjIyMDM5MTc4ODIwMDg5MgABHoIQEUZsbuvWkiQ4KHFskrNDDwMAHWfTetbj_MOR4tpqRlMH5Ant1Cf0Ch7M_aem_NWSTyeIskQhF48AKEZhYfA&FORM=FBKPL1&q=San+Juan+Bautista+St.+corner+Rodriguez+St.%2C+Goa%2C+Camarines+Sur&cp=13.696836%7E123.486397&lvl=16&style=r', '_blank', 'noopener,noreferrer')">📍 View Location</button>
    </div>

</div>

<!-- SERVICES -->
<div id="services" class="panel">
    <h2 class="section-title">Our Services & Pricing</h2>

    <div class="card-box">
        <div class="card">
            <img src="images/full-service.png">
            <h4>Full Service Laundry</h4>
            <p>Regular clothes pricing: PHP 190 up to 8kg, plus PHP 50 for more than 8kg up to 9kg, then plus PHP 190 for every additional 8kg after 9kg.</p>
            <p>We handle washing, drying, and folding. Regular clothes are &#8369;190 for up to 8kg, add &#8369;50 for over 8kg up to 9kg, then add &#8369;190 for every additional 8kg after 9kg.</p>
        </div>

        <div class="card">
            <img src="images/self-service.png">
            <h4>Self Service Laundry</h4>
            <p>Convenient machines for DIY laundry. Wash is ₱60 and dry is ₱65.</p>
        </div>

        <div class="card">
            <img src="images/dry-cleaning.png">
            <h4>Dry Cleaning</h4>
            <p>Professional care for delicate clothes, plus bedsheet or towel loads at ₱190 for up to 6kg.</p>
        </div>
    </div>
</div>

<!-- ABOUT -->
<div id="about" class="panel">
    <h2 class="section-title">About Us</h2>

    <div class="about-box">
        <p>
            At SureClean Laundry Hub, we believe laundry should never be a hassle.
            We're here to make your life easier—whether you prefer the convenience
            of full-service or the freedom of self-service.
        </p>

        <p>
            Founded with the goal of providing top-quality laundry care and exceptional
            customer service, we’re passionate about making your laundry day as stress-free
            as possible. With modern equipment, expert care, and a focus on simplicity,
            we give you more time to focus on what truly matters.
        </p>

        <p>
            We are dedicated to giving you the best laundry experience, whether
            you're a regular or just passing through. No more waiting around or stressing
            over the dirty work—we’ve got it handled, so you can get back to living life.
        </p>
    </div>
</div>

<!-- REVIEWS -->
<div id="reviews" class="panel">
    <h2 class="section-title">Reviews</h2>

    <div class="reviews-box">

        <div class="review-card">
            <div class="review-header">
                <span>Henry Cavill ⭐⭐⭐⭐⭐</span>
                <span>10/01/2026</span>
            </div>
            <p>
                Mabilis, maaasahan! Hindi ko na kailangang mag-alala sa mga damit ko.
                Salamat sa SureClean Laundry Hub sa pag-aalaga ng mga damit ko!
            </p>
        </div>

        <div class="review-card">
            <div class="review-header">
                <span>Bruce Wayne ⭐⭐⭐⭐⭐</span>
                <span>20/01/2026</span>
            </div>
            <p>
                May Batcave ako, pero sa paglalaba, dito ako. Fast, efficient,
                at hindi ko na kailangang maglaba!
            </p>
        </div>

        <div class="review-card">
            <div class="review-header">
                <span>Kim Jong Un ⭐⭐⭐⭐⭐</span>
                <span>05/02/2026</span>
            </div>
            <p>
                Bilang isang lider, mahalaga ang malinis na damit. Maaasahan
                ang serbisyo dito!
            </p>
        </div>

        <div class="review-card">
            <div class="review-header">
                <span>Sherlock Holmes ⭐⭐⭐⭐⭐</span>
                <span>10/02/2026</span>
            </div>
            <p>
                Malinis, mabilis, at walang sablay. Highly recommended.
            </p>
        </div>

    </div>
</div>

<!-- CONTACT -->
<div id="contact" class="panel">
    <h2 class="section-title">Contact Us</h2>

    <div class="contact-box">
        <p><strong>Email:</strong> sureclean@email.com</p>
        <p><strong>Phone:</strong> 0912-345-6789</p>
        <p><strong>Location:</strong> <a href="https://www.bing.com/maps/search?v=2&pc=FACEBK&mid=8100&mkt=en-GB&fbclid=IwY2xjawRZLFJleHRuA2FlbQIxMABicmlkETE1cGkwNlVnOGI2NWpCWnc1c3J0YwZhcHBfaWQQMjIyMDM5MTc4ODIwMDg5MgABHoIQEUZsbuvWkiQ4KHFskrNDDwMAHWfTetbj_MOR4tpqRlMH5Ant1Cf0Ch7M_aem_NWSTyeIskQhF48AKEZhYfA&FORM=FBKPL1&q=San+Juan+Bautista+St.+corner+Rodriguez+St.%2C+Goa%2C+Camarines+Sur&cp=13.696836%7E123.486397&lvl=16&style=r" target="_blank" rel="noopener noreferrer">San Juan Bautista St. corner Rodriguez St., Goa, Camarines Sur</a></p>
        <p><strong>Facebook:</strong> <a href="https://www.facebook.com/profile.php?id=61559587832082" target="_blank" rel="noopener noreferrer">Sure Clean Facebook Page</a></p>

        <br>

        <a class="btn btn-primary" href="https://www.facebook.com/profile.php?id=61559587832082" target="_blank" rel="noopener noreferrer">Message Us on Facebook</a>
    </div>
</div>

<!-- POPUP -->
<div id="popup" class="popup">
    <div class="popup-content">

        <span class="close" onclick="closePopup()">&times;</span>

        <!-- LOGIN -->
        <form method="POST" action="index.php" id="loginForm" class="form-container">
            <h2>Welcome Back</h2>
            <p class="subtitle">Login to your account</p>

            <input type="text" name="phone" placeholder="Phone Number" class="form-input" required>
            <div id="loginPhoneMessage"></div>

            <input type="password" id="loginPassword" name="password" placeholder="Password" class="form-input" required>
            <div id="loginPasswordMessage"></div>

            <button type="submit" name="login" id="loginBtn" class="form-btn">Log In</button>

            <p class="switch-text">
                Don’t have an account?
                <span onclick="showSignup()">Sign Up</span>
            </p>
        </form>

        <!-- SIGN UP -->
        <form method="POST" id="signupForm" class="form-container" style="display:none;">
            <h2>Create Account</h2>
            <p class="subtitle">Join SureClean today</p>

            <input type="text" name="name" placeholder="Full Name" class="form-input" required>
            <input 
                type="text" 
                name="phone" 
                placeholder="Phone Number" 
                class="form-input"
                maxlength="11"
                pattern="\d{11}"
                inputmode="numeric"
                required
            >
            <div id="phoneMessage"></div>
            <input type="password" name="password" placeholder="Password" class="form-input" required>
            <div id="strengthText"></div>
            <input type="password" name="confirm_password" placeholder="Confirm Password" class="form-input" required>

            <button type="submit" name="signup" class="form-btn">Sign Up</button>

            <p class="switch-text">
                Already have an account?
                <span onclick="showLogin()">Log In</span>
            </p>
        </form>

    </div>
</div>

<script>

let loginPhoneValid = false;
let loginPasswordValid = false;
let loginBtn;

let phoneValid = false;
let passwordValid = false;
let signupBtn;

// ===== SECTION: Helper Functions =====
function updateLoginButton() {
    loginBtn.disabled = !(loginPhoneValid && loginPasswordValid);
}

function updateButton() {
    signupBtn.disabled = !(phoneValid && passwordValid);
}

function openPopup(type) {
    document.getElementById("popup").style.display = "flex";
    type === 'signup' ? showSignup() : showLogin();
}

function closePopup() {
    document.getElementById("popup").style.display = "none";

    // RESET FORMS
    document.getElementById("loginForm").reset();
    document.getElementById("signupForm").reset();

    // OPTIONAL: clear messages & styles
    document.getElementById("loginPhoneMessage").innerText = "";
    document.getElementById("loginPasswordMessage").innerText = "";
    document.getElementById("phoneMessage").innerText = "";
    document.getElementById("strengthText").innerText = "";

    // reset borders
    document.querySelectorAll(".form-input").forEach(input => {
        input.style.border = "none";
    });
}

function showSignup() {
    // RESET login form before hiding
    document.getElementById("loginForm").reset();

    document.getElementById("loginPhoneMessage").innerText = "";
    document.getElementById("loginPasswordMessage").innerText = "";

    document.getElementById("loginForm").style.display = "none";
    document.getElementById("signupForm").style.display = "block";

    document.querySelectorAll(".form-input").forEach(input => {
    input.style.border = "none";
    });

    // reset states
    loginPhoneValid = false;
    loginPasswordValid = false;
    updateLoginButton();
}

function showLogin() {
    // RESET signup form before hiding
    document.getElementById("signupForm").reset();

    document.getElementById("phoneMessage").innerText = "";
    document.getElementById("strengthText").innerText = "";

    document.getElementById("signupForm").style.display = "none";
    document.getElementById("loginForm").style.display = "block";

    document.querySelectorAll(".form-input").forEach(input => {
    input.style.border = "none";
    });

    // reset states
    phoneValid = false;
    passwordValid = false;
    updateButton();
}

function showMessage(msg) {
    let popup = document.createElement("div");
    popup.innerHTML = `
        <div class="alert-box">
            <p>${msg}</p>
            <button onclick="this.parentElement.remove()">OK</button>
        </div>
    `;
    document.body.appendChild(popup);
}

document.addEventListener("DOMContentLoaded", function () {

    const phoneInput = document.querySelector('#signupForm input[name="phone"]');
    const phoneMessage = document.getElementById("phoneMessage");

    const passwordInput = document.querySelector('#signupForm input[name="password"]');
    const confirmInput = document.querySelector('#signupForm input[name="confirm_password"]');
    const strengthText = document.getElementById("strengthText");

    signupBtn = document.querySelector('#signupForm button');
    signupBtn.disabled = true;

    // ================= PHONE =================
    phoneInput.addEventListener("input", function () {

        let phone = this.value.replace(/\D/g, '').slice(0, 11);
        this.value = phone;

        if (phone.length < 11) {
            phoneMessage.innerText = "Phone number must be exactly 11 digits";
            phoneMessage.style.color = "red";
            phoneValid = false;
            updateButton();
            return;
        }

        fetch("index.php", {
            method: "POST",
            headers: {
                "Content-Type": "application/x-www-form-urlencoded"
            },
            body: "check_phone=1&phone=" + phone
        })
        .then(res => res.text())
        .then(data => {

            if (data.trim() === "exists") {
                phoneMessage.innerText = "Phone number already exists";
                phoneMessage.style.color = "red";
                phoneInput.style.border = "1px solid red";
                phoneValid = false;
            } else {
                phoneMessage.innerText = "";
                phoneInput.style.border = "1px solid green"; // ✅ ADD THIS
                phoneValid = true;
            }

            updateButton();
        });

    });

    // ================= PASSWORD STRENGTH =================
    passwordInput.addEventListener("input", function () {
        if (this.value.length < 8) {
            strengthText.innerText = "Password must be at least 8 characters";
            strengthText.style.color = "red";
            this.style.border = "1px solid red";
            passwordValid = false;
        } else {
            strengthText.innerText = "";
            this.style.border = "1px solid green";
        }
        checkPasswords();
    });

    // ================= PASSWORD MATCH =================
    function checkPasswords() {

        const password = passwordInput.value;
        const confirm = confirmInput.value;

        // ❌ empty fields
        if (password === "" || confirm === "") {
            confirmInput.style.border = "1px solid #ccc";
            passwordValid = false;
            updateButton();
            return;
        }

        // ❌ length < 8
        if (password.length < 8) {
            passwordValid = false;
            updateButton();
            return;
        }

        // ❌ not match
        if (password !== confirm) {
            confirmInput.style.border = "1px solid red";
            passwordValid = false;
        } 
        // ✅ valid
        else {
            confirmInput.style.border = "1px solid green";
            passwordValid = true;
        }

        updateButton();
    }
    confirmInput.addEventListener("input", checkPasswords);

});

// ================= LOGIN REALTIME =================
document.addEventListener("DOMContentLoaded", function () {



    const loginPhoneInput = document.querySelector('#loginForm input[name="phone"]');
    const loginPasswordInput = document.getElementById("loginPassword");

    const loginPhoneMessage = document.getElementById("loginPhoneMessage");
    const loginPasswordMessage = document.getElementById("loginPasswordMessage");

    loginBtn = document.getElementById("loginBtn");

    // PHONE CHECK
    loginPhoneInput.addEventListener("input", function () {

        let phone = this.value.replace(/\D/g, '').slice(0, 11);
        this.value = phone;

        if (phone.length < 11) {
            loginPhoneMessage.innerText = "Enter 11-digit phone";
            loginPhoneMessage.style.color = "red";
            this.style.border = "1px solid red";
            loginPhoneValid  = false;
            updateLoginButton();
            return;
        }

        fetch("index.php", {
            method: "POST",
            headers: {
                "Content-Type": "application/x-www-form-urlencoded"
            },
            body: "check_login_phone=1&phone=" + phone
        })
        .then(res => res.text())
        .then(data => {

            if (data.trim() === "not_found") {
                loginPhoneMessage.innerText = "Phone not found ";
                loginPhoneMessage.style.color = "red";
                loginPhoneInput.style.border = "1px solid red";
                loginPhoneValid = false;
            } else {
                loginPhoneMessage.innerText = "";
                loginPhoneInput.style.border = "1px solid green";
                loginPhoneValid = true;
            }

            updateLoginButton();
        });
    });

    // PASSWORD CHECK
    loginPasswordInput.addEventListener("input", function () {

        if (this.value.length < 8) {
            loginPasswordMessage.innerText = "Minimum 8 characters";
            loginPasswordMessage.style.color = "red";
            this.style.border = "1px solid red";
            loginPasswordValid = false;
        } else {
            loginPasswordMessage.innerText = "";
            this.style.border = "1px solid green";
            loginPasswordValid = true;
        }

        updateLoginButton();
    });

});

</script>

<?php if($success): ?>
<script>
alert("Account successfully created ✅");
openPopup('login');
</script>
<?php endif; ?>

<?php if(!empty($loginError)): ?>
<script>
document.addEventListener("DOMContentLoaded", function() {

    openPopup('login');

    let error = <?php echo json_encode($loginError); ?>;

    let phoneInput = document.querySelector('#loginForm input[name="phone"]');
    let passwordInput = document.getElementById("loginPassword");

    let phoneMsg = document.getElementById("loginPhoneMessage");
    let passMsg = document.getElementById("loginPasswordMessage");

    if(error.includes("User")) {
        phoneInput.style.border = "1px solid red";
        phoneMsg.innerText = error;
    } else {
        passwordInput.style.border = "1px solid red";
        passMsg.innerText = error;
    }

});
</script>
<?php endif; ?>

</body>
</html>
