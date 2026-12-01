<!DOCTYPE html>
<html lang="en">

<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Login - Multi-Task Project Manager</title>
    <link rel="stylesheet" href="style.css">
</head>

<body>

    <!-- Header -->
    <header>
        <h1>Multi-Task Project Manager</h1>
        <p>Login or Create an Account</p>
    </header>

    <hr>

    <main>

        <!-- User Login -->
        <section id="login">
            <h2>User Login</h2>

            @if ($errors->any())
                <div>
                    <ul>
                        @foreach ($errors->all() as $error)
                            <li>{{ $error }}</li>
                        @endforeach
                    </ul>
                </div>
            @endif
            <form id="loginForm" method="POST" action="/login">
                @csrf

                <label for="email">Email:</label>
                <input type="email" id="email"
                       name="email" required>

                <br><br>

                <label for="password">Password:</label>
                <input type="password" id="password"
                       name="password" required>

                <br><br>

                <button type="submit">Login</button>
            </form>

            <p>Don't have an account? Register below.</p>
        </section>

        <hr>

        <!-- Create Account -->
        <section id="register">
            <h2>Create Account</h2>

            <form id="registerForm">

                <label for="registerEmail">Email:</label>
                <input type="email" id="registerEmail"
                       name="registerEmail" required>

                <br><br>

                <label for="registerPassword">Password:</label>
                <input type="password" id="registerPassword"
                       name="registerPassword" required>

                <br><br>

                <button type="submit">Register</button>
            </form>
        </section>

        <hr>

        <!-- Project Manager Navigation -->
        <section>
            <h3>Project Manager Preview</h3>
            <p>Continue to the main project manager page.</p>

            <a href="index.html">
                Continue to Project Manager
            </a>
        </section>

    </main>

    <hr>

    <!-- Footer -->
    <footer>
        <p>Multi-Task Project Manager</p>
        <p>Software Engineering Project - Trine University</p>
    </footer>

</body>
</html>
