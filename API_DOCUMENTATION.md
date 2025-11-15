# Gym Management System - Backend API Documentation

## Overview
This PHP backend provides a complete REST API for the gym management system with MySQL database integration. It handles user authentication, client management, subscriptions, POS sales, attendance tracking, and more.

## System Requirements
- PHP 7.4 or higher
- MySQL 5.7 or higher
- Apache/Nginx web server
- PDO PHP extension enabled

## Installation

### 1. Database Setup
1. Create a MySQL database named `gym_management`
2. Import the schema file:
```bash
mysql -u root -p gym_management < database/schema.sql
```

### 2. Configuration
Edit `config/database.php` to match your database credentials:
```php
define('DB_HOST', 'localhost');
define('DB_NAME', 'gym_management');
define('DB_USER', 'root');
define('DB_PASS', 'your_password');
```

### 3. Set Master Password
The default master password for admin access is `mhmd321`. To change it:
1. Generate a new password hash using PHP:
```php
echo password_hash('your_new_password', PASSWORD_DEFAULT);
```
2. Update the hash in `api/auth.php` line 102

### 4. Web Server Configuration
Configure your web server to point to the backend directory and enable CORS headers.

## API Endpoints

### Authentication

#### Login
- **Endpoint:** `POST /api/auth.php?action=login`
- **Body:** `{ "username": "string", "password": "string" }`
- **Response:** Returns token and account information

#### Register New Account
- **Endpoint:** `POST /api/auth.php?action=register`
- **Body:** `{ "username": "string", "password": "string", "business_name": "string" }`

#### Admin Login
- **Endpoint:** `POST /api/auth.php?action=admin_login`
- **Body:** `{ "master_password": "string" }`

#### Logout
- **Endpoint:** `POST /api/auth.php?action=logout`
- **Headers:** `Authorization: Bearer {token}`

### Clients

#### Get All Clients
- **Endpoint:** `GET /api/clients.php`
- **Query Params:** `search` (optional)
- **Headers:** `Authorization: Bearer {token}`

#### Get Client Details
- **Endpoint:** `GET /api/clients.php?id={client_id}`
- **Headers:** `Authorization: Bearer {token}`

#### Create Client
- **Endpoint:** `POST /api/clients.php`
- **Headers:** `Authorization: Bearer {token}`
- **Body:**
```json
{
  "first_name": "string",
  "last_name": "string", 
  "phone": "string",
  "gender": "Male|Female",
  "referrals": ["Instagram", "Facebook", "etc"],
  "note": "string",
  "joined_date": "YYYY-MM-DD"
}
```

#### Update Client
- **Endpoint:** `PUT /api/clients.php?id={client_id}`
- **Headers:** `Authorization: Bearer {token}`
- **Body:** Same as create

#### Delete Client
- **Endpoint:** `DELETE /api/clients.php?id={client_id}`
- **Headers:** `Authorization: Bearer {token}`

### Packages (Subscriptions)

#### Get All Packages
- **Endpoint:** `GET /api/packages.php`
- **Headers:** `Authorization: Bearer {token}`

#### Create Package
- **Endpoint:** `POST /api/packages.php`
- **Headers:** `Authorization: Bearer {token}`
- **Body:**
```json
{
  "name": "Monthly Gym",
  "price": 10,
  "currency": "USD",
  "duration_days": 30,
  "start_date": "YYYY-MM-DD",
  "end_date": "YYYY-MM-DD"
}
```

#### Assign Package to Client
- **Endpoint:** `POST /api/packages.php?action=assign`
- **Headers:** `Authorization: Bearer {token}`
- **Body:**
```json
{
  "client_id": 1,
  "package_id": 1
}
```

### POS Items

#### Get All Items
- **Endpoint:** `GET /api/items.php`
- **Headers:** `Authorization: Bearer {token}`

#### Create Item
- **Endpoint:** `POST /api/items.php`
- **Headers:** `Authorization: Bearer {token}`
- **Body:**
```json
{
  "name": "Water 0.5L",
  "price": 5000,
  "currency": "LBP",
  "stock": 100
}
```

#### Process Sale
- **Endpoint:** `POST /api/items.php?action=sale`
- **Headers:** `Authorization: Bearer {token}`
- **Body:**
```json
{
  "items": [
    {
      "id": 1,
      "quantity": 2,
      "is_refund": false
    }
  ],
  "client_id": 1,
  "is_debt": false,
  "staff_name": "John"
}
```

### Sales & Reports

#### Get Sales by Date
- **Endpoint:** `GET /api/sales.php?action=by_date&date=YYYY-MM-DD`
- **Headers:** `Authorization: Bearer {token}`

#### Get Sales Report
- **Endpoint:** `GET /api/sales.php?action=report&start_date=YYYY-MM-DD&end_date=YYYY-MM-DD`
- **Headers:** `Authorization: Bearer {token}`

#### Add Expense
- **Endpoint:** `POST /api/sales.php?action=add_expense`
- **Headers:** `Authorization: Bearer {token}`
- **Body:**
```json
{
  "amount": 100,
  "currency": "USD|LBP",
  "description": "Rent payment",
  "staff_name": "Admin"
}
```

### Debts

#### Get All Debts
- **Endpoint:** `GET /api/debts.php?action=all&search=&unpaid_only=true`
- **Headers:** `Authorization: Bearer {token}`

#### Get Client Debts
- **Endpoint:** `GET /api/debts.php?action=client&client_id={id}`
- **Headers:** `Authorization: Bearer {token}`

#### Mark Debt as Paid
- **Endpoint:** `POST /api/debts.php?action=mark_paid`
- **Headers:** `Authorization: Bearer {token}`
- **Body:** `{ "debt_id": 1 }`

#### Mark All Client Debts as Paid
- **Endpoint:** `POST /api/debts.php?action=mark_all_paid`
- **Headers:** `Authorization: Bearer {token}`
- **Body:** `{ "client_id": 1 }`

### Attendance

#### Mark Attendance
- **Endpoint:** `POST /api/attendance.php?action=mark`
- **Headers:** `Authorization: Bearer {token}`
- **Body:** `{ "client_id": 1, "date": "YYYY-MM-DD" }`

#### Get Attendance by Date
- **Endpoint:** `GET /api/attendance.php?action=by_date&date=YYYY-MM-DD`
- **Headers:** `Authorization: Bearer {token}`

#### Get Client Attendance History
- **Endpoint:** `GET /api/attendance.php?action=client_history&client_id={id}`
- **Headers:** `Authorization: Bearer {token}`

### WhatsApp Campaigns

#### Get Target Audience
- **Endpoint:** `GET /api/campaigns.php?action=get_audience&target=active|expired|all`
- **Headers:** `Authorization: Bearer {token}`

#### Create Campaign
- **Endpoint:** `POST /api/campaigns.php?action=create`
- **Headers:** `Authorization: Bearer {token}`
- **Body:**
```json
{
  "target_audience": "expired",
  "message": "Your message here",
  "country_code": "961",
  "search": "",
  "referral": ""
}
```

### Settings

#### Get Settings
- **Endpoint:** `GET /api/settings.php?action=get`
- **Headers:** `Authorization: Bearer {token}`

#### Update Currency
- **Endpoint:** `POST /api/settings.php?action=update_currency`
- **Headers:** `Authorization: Bearer {token}`
- **Body:** `{ "currency": "USD|LBP" }`

#### Update FX Rate
- **Endpoint:** `POST /api/settings.php?action=update_fx_rate`
- **Headers:** `Authorization: Bearer {token}`
- **Body:** `{ "fx_rate": 90000 }`

#### Refund Subscription
- **Endpoint:** `POST /api/settings.php?action=refund`
- **Headers:** `Authorization: Bearer {token}`
- **Body:** `{ "client_id": 1 }`

## Frontend Integration

### Using the API Client
Include the `js/api-client.js` file in your HTML:

```html
<script src="/backend/js/api-client.js"></script>
```

### Example Usage
```javascript
// Login
const loginResult = await API.auth.login('username', 'password');
if (loginResult.success) {
    console.log('Logged in successfully');
}

// Get all clients
const clientsResult = await API.clients.getAll();
if (clientsResult.success) {
    console.log('Clients:', clientsResult.data);
}

// Create a new client
const newClient = {
    first_name: 'John',
    last_name: 'Doe',
    phone: '70123456',
    gender: 'Male',
    referrals: ['Instagram']
};
const createResult = await API.clients.create(newClient);

// Process a sale
const saleData = {
    items: [
        { id: 1, quantity: 2 }
    ],
    client_id: 5,
    is_debt: false
};
const saleResult = await API.items.processSale(saleData);
```

### Modifying the Frontend HTML
To integrate the backend API with your existing HTML file:

1. Add the API client script:
```html
<script src="backend/js/api-client.js"></script>
```

2. Replace localStorage calls with API calls:
```javascript
// Instead of:
localStorage.setItem('clients', JSON.stringify(clients));

// Use:
await API.clients.create(clientData);
```

3. Update the authentication flow to use the API:
```javascript
// Login function
async function doLogin(username, password) {
    const result = await API.auth.login(username, password);
    if (result.success) {
        // Store token and redirect
        window.location.href = 'dashboard.html';
    } else {
        alert('Login failed: ' + result.message);
    }
}
```

## Security Notes

1. **Change Default Passwords**: Always change the master password and create strong passwords for accounts
2. **Use HTTPS**: Deploy the API over HTTPS in production
3. **Token Expiration**: Tokens expire after 24 hours by default
4. **Input Validation**: All inputs are validated and sanitized
5. **SQL Injection Protection**: Uses prepared statements throughout

## Troubleshooting

### Common Issues

1. **"Connection failed" error**
   - Check database credentials in config/database.php
   - Ensure MySQL server is running
   - Verify database exists

2. **"Unauthorized" responses**
   - Check if token is being sent in Authorization header
   - Verify token hasn't expired
   - Ensure correct format: `Bearer {token}`

3. **CORS errors**
   - Add appropriate CORS headers to your web server config
   - Or use the included headers in each API file

4. **500 Internal Server Error**
   - Check PHP error logs
   - Ensure all required PHP extensions are enabled
   - Verify file permissions (755 for directories, 644 for files)

## Support
For issues or questions, please check the documentation or contact the development team.

## License
This system is proprietary software. All rights reserved.
