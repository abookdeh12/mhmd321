// Gym Management System API Client
// This file provides a JavaScript interface to connect the frontend with the PHP backend

const API = {
    // Base URL for API endpoints - adjust this to match your server
    baseURL: 'http://localhost/backend/api',
    
    // Store authentication token
    token: localStorage.getItem('auth_token') || null,
    
    // Helper method for API requests
    async request(endpoint, method = 'GET', data = null) {
        const url = `${this.baseURL}${endpoint}`;
        const options = {
            method,
            headers: {
                'Content-Type': 'application/json',
                'Authorization': this.token ? `Bearer ${this.token}` : ''
            }
        };
        
        if (data && method !== 'GET') {
            options.body = JSON.stringify(data);
        }
        
        try {
            const response = await fetch(url, options);
            const result = await response.json();
            
            if (!result.success && result.message === 'Unauthorized') {
                // Redirect to login if token is invalid
                localStorage.removeItem('auth_token');
                window.location.href = '/login';
            }
            
            return result;
        } catch (error) {
            console.error('API Error:', error);
            return { success: false, message: error.message };
        }
    },
    
    // Authentication endpoints
    auth: {
        async login(username, password) {
            const result = await API.request('/auth.php?action=login', 'POST', { username, password });
            if (result.success) {
                API.token = result.token;
                localStorage.setItem('auth_token', result.token);
                localStorage.setItem('account_data', JSON.stringify(result.account));
            }
            return result;
        },
        
        async register(username, password, businessName) {
            return await API.request('/auth.php?action=register', 'POST', { 
                username, 
                password, 
                business_name: businessName 
            });
        },
        
        async adminLogin(masterPassword) {
            const result = await API.request('/auth.php?action=admin_login', 'POST', { 
                master_password: masterPassword 
            });
            if (result.success) {
                API.token = result.token;
                localStorage.setItem('admin_token', result.token);
            }
            return result;
        },
        
        async staffLogin(accountId, ownerPassword) {
            const result = await API.request('/auth.php?action=staff_login', 'POST', { 
                account_id: accountId,
                owner_password: ownerPassword
            });
            if (result.success) {
                API.token = result.token;
                localStorage.setItem('auth_token', result.token);
                localStorage.setItem('user_role', 'staff');
            }
            return result;
        },
        
        async logout() {
            const result = await API.request('/auth.php?action=logout', 'POST');
            localStorage.removeItem('auth_token');
            localStorage.removeItem('account_data');
            localStorage.removeItem('user_role');
            API.token = null;
            return result;
        },
        
        async verifyToken() {
            return await API.request('/auth.php?action=verify_token');
        },
        
        async updateOwnerPassword(currentPassword, newPassword) {
            return await API.request('/auth.php?action=update_owner_password', 'POST', {
                current_password: currentPassword,
                new_password: newPassword
            });
        }
    },
    
    // Clients endpoints
    clients: {
        async getAll(search = '') {
            return await API.request(`/clients.php?search=${encodeURIComponent(search)}`);
        },
        
        async getOne(clientId) {
            return await API.request(`/clients.php?id=${clientId}`);
        },
        
        async create(clientData) {
            return await API.request('/clients.php', 'POST', clientData);
        },
        
        async update(clientId, clientData) {
            return await API.request(`/clients.php?id=${clientId}`, 'PUT', clientData);
        },
        
        async delete(clientId) {
            return await API.request(`/clients.php?id=${clientId}`, 'DELETE');
        },
        
        async getStatistics() {
            return await API.request('/clients.php?action=statistics');
        }
    },
    
    // Packages endpoints
    packages: {
        async getAll() {
            return await API.request('/packages.php');
        },
        
        async create(packageData) {
            return await API.request('/packages.php', 'POST', packageData);
        },
        
        async update(packageId, packageData) {
            return await API.request(`/packages.php?id=${packageId}`, 'PUT', packageData);
        },
        
        async delete(packageId) {
            return await API.request(`/packages.php?id=${packageId}`, 'DELETE');
        },
        
        async assignToClient(clientId, packageId) {
            return await API.request('/packages.php?action=assign', 'POST', {
                client_id: clientId,
                package_id: packageId
            });
        }
    },
    
    // Items endpoints
    items: {
        async getAll() {
            return await API.request('/items.php');
        },
        
        async create(itemData) {
            return await API.request('/items.php', 'POST', itemData);
        },
        
        async update(itemId, itemData) {
            return await API.request(`/items.php?id=${itemId}`, 'PUT', itemData);
        },
        
        async delete(itemId) {
            return await API.request(`/items.php?id=${itemId}`, 'DELETE');
        },
        
        async processSale(saleData) {
            return await API.request('/items.php?action=sale', 'POST', saleData);
        }
    },
    
    // Sales endpoints
    sales: {
        async getByDate(date = null) {
            const dateParam = date ? `&date=${date}` : '';
            return await API.request(`/sales.php?action=by_date${dateParam}`);
        },
        
        async getReport(startDate, endDate) {
            return await API.request(`/sales.php?action=report&start_date=${startDate}&end_date=${endDate}`);
        },
        
        async addExpense(expenseData) {
            return await API.request('/sales.php?action=add_expense', 'POST', expenseData);
        }
    },
    
    // Debts endpoints
    debts: {
        async getAll(search = '', unpaidOnly = true) {
            return await API.request(`/debts.php?action=all&search=${search}&unpaid_only=${unpaidOnly}`);
        },
        
        async getClientDebts(clientId) {
            return await API.request(`/debts.php?action=client&client_id=${clientId}`);
        },
        
        async markPaid(debtId) {
            return await API.request('/debts.php?action=mark_paid', 'POST', { debt_id: debtId });
        },
        
        async markAllClientDebtsPaid(clientId) {
            return await API.request('/debts.php?action=mark_all_paid', 'POST', { client_id: clientId });
        }
    },
    
    // Reports endpoints
    reports: {
        async getDashboard() {
            return await API.request('/reports.php?action=dashboard');
        },
        
        async getClients(filter = 'all', search = '', startDate = null, endDate = null) {
            let url = `/reports.php?action=clients&filter=${filter}&search=${search}`;
            if (startDate) url += `&start_date=${startDate}`;
            if (endDate) url += `&end_date=${endDate}`;
            return await API.request(url);
        },
        
        async getNewMembers(startDate = null, endDate = null, search = '') {
            let url = `/reports.php?action=new_members&search=${search}`;
            if (startDate) url += `&start_date=${startDate}`;
            if (endDate) url += `&end_date=${endDate}`;
            return await API.request(url);
        },
        
        async getDaily(startDate = null, endDate = null, month = null, year = null) {
            let url = '/reports.php?action=daily';
            if (startDate) url += `&start_date=${startDate}`;
            if (endDate) url += `&end_date=${endDate}`;
            if (month) url += `&month=${month}`;
            if (year) url += `&year=${year}`;
            return await API.request(url);
        }
    },
    
    // Settings endpoints
    settings: {
        async get() {
            return await API.request('/settings.php?action=get');
        },
        
        async updateCurrency(currency) {
            return await API.request('/settings.php?action=update_currency', 'POST', { currency });
        },
        
        async updateFxRate(fxRate) {
            return await API.request('/settings.php?action=update_fx_rate', 'POST', { fx_rate: fxRate });
        },
        
        async updateSettingsPassword(currentPassword, newPassword) {
            return await API.request('/settings.php?action=update_settings_password', 'POST', {
                current_password: currentPassword,
                new_password: newPassword
            });
        },
        
        async unlock(settingsPassword) {
            return await API.request('/settings.php?action=unlock', 'POST', { 
                settings_password: settingsPassword 
            });
        },
        
        async refundSubscription(clientId) {
            return await API.request('/settings.php?action=refund', 'POST', { client_id: clientId });
        }
    },
    
    // Attendance endpoints
    attendance: {
        async mark(clientId, date = null) {
            return await API.request('/attendance.php?action=mark', 'POST', { client_id: clientId, date });
        },
        
        async getByDate(date = null) {
            const dateParam = date ? `&date=${date}` : '';
            return await API.request(`/attendance.php?action=by_date${dateParam}`);
        },
        
        async getClientHistory(clientId, startDate = null, endDate = null) {
            let url = `/attendance.php?action=client_history&client_id=${clientId}`;
            if (startDate) url += `&start_date=${startDate}`;
            if (endDate) url += `&end_date=${endDate}`;
            return await API.request(url);
        },
        
        async getStatistics(month = null) {
            const monthParam = month ? `&month=${month}` : '';
            return await API.request(`/attendance.php?action=statistics${monthParam}`);
        }
    },
    
    // Campaigns endpoints
    campaigns: {
        async getAudience(target = 'expired', search = '', referral = '') {
            return await API.request(`/campaigns.php?action=get_audience&target=${target}&search=${search}&referral=${referral}`);
        },
        
        async create(campaignData) {
            return await API.request('/campaigns.php?action=create', 'POST', campaignData);
        },
        
        async getHistory(limit = 10) {
            return await API.request(`/campaigns.php?action=history&limit=${limit}`);
        },
        
        async markSent(campaignId, clientId) {
            return await API.request('/campaigns.php?action=mark_sent', 'POST', {
                campaign_id: campaignId,
                client_id: clientId
            });
        }
    }
};

// Export for use in other scripts
if (typeof module !== 'undefined' && module.exports) {
    module.exports = API;
}
