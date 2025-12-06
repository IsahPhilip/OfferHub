export function initRevenueChart(data) {
    const revenueCtx = document.getElementById('revenueChart').getContext('2d');
    return new Chart(revenueCtx, {
        type: 'line',
        data: {
            labels: data.revenue_labels,
            datasets: [{
                label: 'Revenue',
                data: data.revenue_data,
                borderColor: '#FF7811',
                backgroundColor: 'rgba(244, 163, 0, 0.2)',
                tension: 0.4,
                fill: false,
                pointBackgroundColor: '#fff',
                pointBorderColor: '#FF7811',
                pointHoverRadius: 6,
                borderWidth: 3,
                yAxisID: 'y-revenue'
            }, {
                label: 'Order',
                data: data.order_data,
                borderColor: '#00A1D6',
                backgroundColor: 'rgba(0, 161, 214, 0.2)',
                tension: 0.4,
                borderDash: [10,5],
                fill: false,
                pointRadius: 0,
                borderWidth: 2,
                yAxisID: 'y-orders'
            }]
        },
        options: {
            responsive: true,
            maintainAspectRatio: false,
            plugins: {
                tooltip: { mode: 'index', intersect: false },
                legend: { labels: { usePointStyle: true } },
                title: { display: true, text: 'Revenue and Orders Over Time', ariaLabel: 'Chart showing revenue and order trends' }
            },
            interaction: { mode: 'nearest', intersect: false },
            scales: {
                'y-revenue': {
                    type: 'linear',
                    display: true,
                    position: 'left',
                    beginAtZero: true,
                    ticks: { callback: value => (value/1000).toFixed(0) + 'K' },
                    title: { display: true, text: 'Revenue ($)' }
                },
                'y-orders': {
                    type: 'linear',
                    display: true,
                    position: 'right',
                    beginAtZero: true,
                    grid: { drawOnChartArea: false },
                    title: { display: true, text: 'Orders' }
                }
            }
        }
    });
}

export function initCategoryChart(data) {
    const categoryCtx = document.getElementById('categoryChart').getContext('2d');
    return new Chart(categoryCtx, {
        type: 'doughnut',
        data: {
            labels: data.categories.map(c => c.categoryName),
            datasets: [{
                data: data.categories.map(c => c.sales),
                backgroundColor: ['#FF7811', '#FFA366', '#FFB380', '#FFC199'],
                borderWidth: 3,
                borderColor: '#fff',
                cutout: '80%'
            }]
        },
        options: {
            responsive: true,
            plugins: {
                legend: { display: false },
                tooltip: { enabled: true },
                title: { display: true, text: 'Sales by Category', ariaLabel: 'Chart showing sales distribution by category' }
            }
        }
    });
}

export function initMonthlyChart(data) {
    const monthlyCanvas = document.getElementById('monthlyChart');
    if (!monthlyCanvas || !data.monthly_target || data.monthly_target.target === 0) {
        if (monthlyCanvas) monthlyCanvas.style.display = 'none';
        return null;
    }
    monthlyCanvas.style.display = 'block';
    const monthlyCtx = monthlyCanvas.getContext('2d');
    return new Chart(monthlyCtx, {
        type: 'doughnut',
        data: {
            labels: ['Achieved', 'Remaining'],
            datasets: [{
                data: [data.monthly_target.percentage, Math.max(0, 100 - data.monthly_target.percentage)],
                backgroundColor: ['#FF7811', '#FFE0CC'],
                borderWidth: 0,
                cutout: '80%'
            }]
        },
        options: {
            responsive: true,
            circumference: 180,
            rotation: 270,
            plugins: {
                tooltip: {
                    enabled: true,
                    callbacks: {
                        label: context => {
                            const label = context.label || '';
                            const value = context.raw || 0;
                            return `${label}: ${value.toFixed(1)}%`;
                        }
                    }
                },
                legend: { display: true, position: 'bottom' },
                title: { display: true, text: 'Monthly Target Progress', ariaLabel: 'Chart showing monthly target achievement' }
            }
        }
    });
}

export function initConversionChart(data) {
    const conversionCtx = document.getElementById('conversionRateChart').getContext('2d');
    if (!data.conversion_rate || Object.values(data.conversion_rate).every(val => val === 0)) {
        conversionCtx.canvas.style.display = 'none';
        return null;
    }
    conversionCtx.canvas.style.display = 'block';
    return new Chart(conversionCtx, {
        type: 'bar',
        data: {
            labels: ['Registrations', 'Logins', 'Add to Cart', 'Proceed to Checkout', 'Completed Purchases', 'Order Confirmations', 'Abandoned Carts'],
            datasets: [{
                label: 'Conversions',
                data: [
                    data.conversion_rate.user_register,
                    data.conversion_rate.user_login,
                    data.conversion_rate.add_to_cart,
                    data.conversion_rate.proceed_to_checkout,
                    data.conversion_rate.completed_purchases,
                    data.conversion_rate.view_order_confirmation,
                    data.conversion_rate.abandoned_carts
                ],
                backgroundColor: ['#FF7811', '#FFA366', '#FFB380', '#FFC199', '#FFD1B3', '#FFE0B3', '#FFF0CC'],
                borderRadius: 10,
                barPercentage: 0.7
            }]
        },
        options: {
            responsive: true,
            plugins: {
                legend: { display: true, position: 'top' },
                tooltip: {
                    enabled: true,
                    callbacks: {
                        label: context => `${context.label}: ${context.raw.toLocaleString()}`
                    }
                },
                title: { display: true, text: 'Conversion Funnel', ariaLabel: 'Chart showing conversion rates by funnel stage' }
            },
            scales: {
                y: {
                    beginAtZero: true,
                    title: { display: true, text: 'Count' }
                },
                x: {
                    title: { display: true, text: 'Funnel Stage' }
                }
            }
        }
    });
}

export function initTrafficChart(data) {
    const trafficCtx = document.getElementById('trafficSourcesChart').getContext('2d');
    return new Chart(trafficCtx, {
        type: 'bar',
        data: {
            labels: data.traffic_sources.map(t => t.source),
            datasets: [{
                label: 'Traffic Sources',
                data: data.traffic_sources.map(t => t.percentage),
                backgroundColor: ['#FF7811', '#ffcc80', '#ffd699', '#ffe0b3', '#FFD1B3'],
                borderWidth: 1
            }]
        },
        options: {
            indexAxis: 'y',
            responsive: true,
            plugins: {
                legend: { display: false },
                tooltip: {
                    callbacks: {
                        label: context => `${context.label}: ${context.raw.toFixed(1)}%`
                    }
                },
                title: { display: true, text: 'Traffic Sources Distribution', ariaLabel: 'Chart showing traffic source percentages' }
            },
            scales: {
                x: {
                    beginAtZero: true,
                    max: 100,
                    title: { display: true, text: 'Percentage (%)' }
                },
                y: { beginAtZero: true }
            }
        }
    });
}

export function initCountryUsersChart(data) {
    const countryCtx = document.getElementById('countryUsersChart').getContext('2d');
    return new Chart(countryCtx, {
        type: 'pie',
        data: {
            labels: data.active_users_by_country.map(c => c.country),
            datasets: [{
                label: 'Active Users by Country',
                data: data.active_users_by_country.map(c => c.users),
                backgroundColor: ['#FF7811', '#FFA366', '#FFB380', '#FFC199'],
                borderWidth: 1,
                borderColor: '#fff'
            }]
        },
        options: {
            responsive: true,
            plugins: {
                legend: { display: false },
                tooltip: { enabled: true },
                title: { display: true, text: 'Active Users by Country', ariaLabel: 'Chart showing active users by country' }
            }
        }
    });
}

export function initTrafficByPageChart(data) {
    const pageCtx = document.getElementById('trafficByPageChart').getContext('2d');
    return new Chart(pageCtx, {
        type: 'bar',
        data: {
            labels: data.traffic_by_page.map(t => t.page),
            datasets: [{
                label: 'Visits by Page',
                data: data.traffic_by_page.map(t => t.visits),
                backgroundColor: ['#FF7811', '#FFA366', '#FFB380', '#FFC199', '#FFD1B3'],
                borderRadius: 10,
                barPercentage: 0.5
            }]
        },
        options: {
            responsive: true,
            plugins: {
                legend: { display: true, position: 'top' },
                tooltip: {
                    enabled: true,
                    callbacks: {
                        label: context => `${context.label}: ${context.raw.toLocaleString()} visits`
                    }
                },
                title: { display: true, text: 'Traffic by Page', ariaLabel: 'Chart showing page visit counts' }
            },
            scales: {
                y: {
                    beginAtZero: true,
                    title: { display: true, text: 'Visits' }
                },
                x: {
                    title: { display: true, text: 'Page' }
                }
            }
        }
    });
}

export function initTrafficByCampaignChart(data) {
    const campaignCtx = document.getElementById('trafficByCampaignChart').getContext('2d');
    return new Chart(campaignCtx, {
        type: 'pie',
        data: {
            labels: data.traffic_by_campaign.map(t => t.campaign),
            datasets: [{
                label: 'Visits by Campaign',
                data: data.traffic_by_campaign.map(t => t.visits),
                backgroundColor: ['#FF7811', '#ffcc80', '#ffd699', '#ffe0b3', '#FFD1B3'],
                borderWidth: 1,
                borderColor: '#fff'
            }]
        },
        options: {
            responsive: true,
            plugins: {
                legend: { display: false },
                tooltip: {
                    enabled: true,
                    callbacks: {
                        label: context => `${context.label}: ${context.raw.toLocaleString()} visits`
                    }
                },
                title: { display: true, text: 'Traffic by Campaign', ariaLabel: 'Chart showing campaign visit counts' }
            }
        }
    });
}

export function initCampaignConversionChart(data) {
    const conversionCtx = document.getElementById('campaignConversionChart').getContext('2d');
    if (!data.campaign_conversions || data.campaign_conversions.length === 0) {
        conversionCtx.canvas.style.display = 'none';
        return null;
    }
    conversionCtx.canvas.style.display = 'block';
    const labels = data.campaign_conversions.map(c => c.campaign);
    return new Chart(conversionCtx, {
        type: 'bar',
        data: {
            labels: labels,
            datasets: [
                {
                    label: 'Registrations (%)',
                    data: data.campaign_conversions.map(c => c.conversion_rates.user_register),
                    backgroundColor: '#FF7811',
                    borderRadius: 5,
                    barPercentage: 0.1
                },
                {
                    label: 'Logins (%)',
                    data: data.campaign_conversions.map(c => c.conversion_rates.user_login),
                    backgroundColor: '#FFA366',
                    borderRadius: 5,
                    barPercentage: 0.1
                },
                {
                    label: 'Add to Cart (%)',
                    data: data.campaign_conversions.map(c => c.conversion_rates.add_to_cart),
                    backgroundColor: '#FFB380',
                    borderRadius: 5,
                    barPercentage: 0.1
                },
                {
                    label: 'Checkout (%)',
                    data: data.campaign_conversions.map(c => c.conversion_rates.proceed_to_checkout),
                    backgroundColor: '#FFC199',
                    borderRadius: 5,
                    barPercentage: 0.1
                },
                {
                    label: 'Payments (%)',
                    data: data.campaign_conversions.map(c => c.conversion_rates.payment_processed),
                    backgroundColor: '#FFD1B3',
                    borderRadius: 5,
                    barPercentage: 0.1
                },
                {
                    label: 'Purchases (%)',
                    data: data.campaign_conversions.map(c => c.conversion_rates.completed_purchases),
                    backgroundColor: '#FFE0B3',
                    borderRadius: 5,
                    barPercentage: 0.1
                },
                {
                    label: 'Confirmations (%)',
                    data: data.campaign_conversions.map(c => c.conversion_rates.view_order_confirmation),
                    backgroundColor: '#FFF0CC',
                    borderRadius: 5,
                    barPercentage: 0.1
                },
                {
                    label: 'Abandoned (%)',
                    data: data.campaign_conversions.map(c => c.conversion_rates.abandoned_carts),
                    backgroundColor: '#D3D3D3',
                    borderRadius: 5,
                    barPercentage: 0.1
                }
            ]
        },
        options: {
            responsive: true,
            plugins: {
                legend: { display: true, position: 'top' },
                tooltip: {
                    enabled: true,
                    callbacks: {
                        label: context => `${context.dataset.label}: ${context.raw.toFixed(1)}%`
                    }
                },
                title: { display: true, text: 'Campaign Conversion Rates', ariaLabel: 'Chart showing conversion rates by campaign' }
            },
            scales: {
                y: {
                    beginAtZero: true,
                    max: 100,
                    title: { display: true, text: 'Conversion Rate (%)' }
                },
                x: {
                    title: { display: true, text: 'Campaign' }
                }
            }
        }
    });
}

export function initMonthlyTargetChart(data) {
    const targetCtx = document.getElementById('monthlyTargetChart').getContext('2d');
    if (!data.monthly_targets || data.monthly_targets.length === 0) {
        targetCtx.canvas.style.display = 'none';
        return null;
    }
    targetCtx.canvas.style.display = 'block';
    return new Chart(targetCtx, {
        type: 'bar',
        data: {
            labels: data.monthly_targets.map(t => t.month),
            datasets: [
                {
                    label: 'Target ($)',
                    data: data.monthly_targets.map(t => t.target),
                    backgroundColor: '#FF7811',
                    borderRadius: 5,
                    barPercentage: 0.45
                },
                {
                    label: 'Achieved ($)',
                    data: data.monthly_targets.map(t => t.achieved),
                    backgroundColor: '#FFA366',
                    borderRadius: 5,
                    barPercentage: 0.45
                }
            ]
        },
        options: {
            responsive: true,
            plugins: {
                legend: { display: true, position: 'top' },
                tooltip: {
                    enabled: true,
                    callbacks: {
                        label: context => `${context.dataset.label}: $${context.raw.toLocaleString()}`
                    }
                },
                title: { display: true, text: 'Monthly Targets vs Achieved', ariaLabel: 'Chart showing monthly target vs achieved amounts' }
            },
            scales: {
                y: {
                    beginAtZero: true,
                    title: { display: true, text: 'Amount ($)' },
                    ticks: { callback: value => (value/1000).toFixed(0) + 'K' }
                },
                x: {
                    title: { display: true, text: 'Month' }
                }
            }
        }
    });
}