# Quick Setup Guide - Gym Management Backend

## Step 1: Install XAMPP or WAMP
Download and install XAMPP from https://www.apachefriends.org/

## Step 2: Setup Database
1. Start XAMPP Control Panel
2. Start Apache and MySQL services
3. Open phpMyAdmin (http://localhost/phpmyadmin)
4. Create new database: `gym_management`
5. Import the schema:
   - Click on `gym_management` database
   - Go to Import tab
   - Choose file: `backend/database/schema.sql`
   - Click Go

## Step 3: Configure Database Connection
Edit `backend/config/database.php`:
```php
define('DB_HOST', 'localhost');
define('DB_NAME', 'gym_management');
define('DB_USER', 'root');
define('DB_PASS', ''); // Leave empty for XAMPP default
```

## Step 4: Place Files in Web Directory
Copy the `backend` folder to:
- XAMPP: `C:\xampp\htdocs\`
- WAMP: `C:\wamp64\www\`

## Step 5: Test the API
Open browser and go to:
http://localhost/backend/api/auth.php?action=verify_token

You should see: `{"success":false,"message":"Invalid or expired token"}`

## Step 6: Connect Frontend to Backend
Add this to your HTML file before closing </body>:
```html
<script>
// Configure API endpoint
const API_BASE = 'http://localhost/backend/api';

// Example: Replace localStorage with API calls
async function loginUser(username, password) {
    try {
        const response = await fetch(API_BASE + '/auth.php?action=login', {
            method: 'POST',
            headers: {
                'Content-Type': 'application/json'
            },
            body: JSON.stringify({ username, password })
        });
        
        const result = await response.json();
        
        if (result.success) {
            localStorage.setItem('auth_token', result.token);
            localStorage.setItem('account_data', JSON.stringify(result.account));
            window.location.reload();
        } else {
            alert('Login failed: ' + result.message);
        }
    } catch (error) {
        alert('Connection error: ' + error.message);
    }
}
</script>
```

## Step 7: Create First Account
Use the registration endpoint or run this SQL in phpMyAdmin:
```sql
INSERT INTO accounts (username, password, business_name) 
VALUES ('admin', '$2y$10$4vP3oREknVwH9IqCxM9WiuF.GQDxkqMRKn.Jt3SBkO5Vow9BnYEhm', 'My Gym');

INSERT INTO account_settings (account_id, currency, fx_rate) 
VALUES (1, 'USD', 90000);
```
Login: admin / Password: mhmd321

## Default Credentials
- Master Admin Password: `mhmd321`
- First Account: `admin` / `mhmd321`

## Testing the System
1. Open: http://localhost/backend/API_DOCUMENTATION.md
2. Use Postman or browser to test endpoints
3. Check phpMyAdmin to see data being saved

## Common Issues & Solutions

### Cannot connect to database
- Make sure MySQL is running in XAMPP
- Check database name is correct
- Verify username/password

### CORS errors in browser
Add to .htaccess in backend folder:
```
Header set Access-Control-Allow-Origin "*"
Header set Access-Control-Allow-Methods "GET, POST, PUT, DELETE, OPTIONS"
Header set Access-Control-Allow-Headers "Content-Type, Authorization"
```

### 404 Not Found errors
- Check files are in correct directory
- Ensure Apache is running
- Verify URL is correct

## Need Help?
Check the full documentation at: backend/API_DOCUMENTATION.md
