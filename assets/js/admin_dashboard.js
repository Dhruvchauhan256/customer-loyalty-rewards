document.addEventListener('DOMContentLoaded', () => {
    const dataEl = document.getElementById('adminChartData');
    if (!dataEl || typeof Chart === 'undefined') {
        return;
    }

    let payload;
    try {
        payload = JSON.parse(dataEl.textContent || '{}');
    } catch (err) {
        return;
    }

    // 1. Monthly Registrations vs Purchase Claims Chart
    const timelineCanvas = document.getElementById('monthlyActivityChart');
    const timeline = payload.monthly_timeline || { labels: [], registrations: [], claims: [] };

    if (timelineCanvas && Array.isArray(timeline.labels) && timeline.labels.length > 0) {
        new Chart(timelineCanvas, {
            type: 'bar',
            data: {
                labels: timeline.labels,
                datasets: [
                    {
                        label: 'Customer Registrations',
                        data: timeline.registrations,
                        backgroundColor: 'rgba(79, 70, 229, 0.85)',
                        borderRadius: 6,
                        maxBarThickness: 28
                    },
                    {
                        label: 'Purchase Claims',
                        data: timeline.claims,
                        backgroundColor: 'rgba(6, 182, 212, 0.85)',
                        borderRadius: 6,
                        maxBarThickness: 28
                    }
                ]
            },
            options: {
                responsive: true,
                maintainAspectRatio: false,
                plugins: {
                    legend: {
                        position: 'bottom',
                        labels: { usePointStyle: true, padding: 16 }
                    }
                },
                scales: {
                    y: {
                        beginAtZero: true,
                        ticks: { precision: 0 },
                        grid: { color: 'rgba(148, 163, 184, 0.18)' }
                    },
                    x: {
                        grid: { display: false }
                    }
                }
            }
        });
    }

    // 2. Claims Verification Status Doughnut Chart
    const statusCanvas = document.getElementById('claimsStatusChart');
    const statusData = payload.claims_by_status || { approved: 0, pending_review: 0, rejected: 0 };
    const totalClaims = (statusData.approved || 0) + (statusData.pending_review || 0) + (statusData.rejected || 0);

    if (statusCanvas && totalClaims > 0) {
        new Chart(statusCanvas, {
            type: 'doughnut',
            data: {
                labels: ['Approved', 'Pending Review', 'Rejected'],
                datasets: [
                    {
                        data: [
                            statusData.approved || 0,
                            statusData.pending_review || 0,
                            statusData.rejected || 0
                        ],
                        backgroundColor: ['#10B981', '#F59E0B', '#F43F5E'],
                        borderWidth: 2,
                        borderColor: '#FFFFFF'
                    }
                ]
            },
            options: {
                responsive: true,
                maintainAspectRatio: false,
                cutout: '66%',
                plugins: {
                    legend: {
                        position: 'bottom',
                        labels: { usePointStyle: true, padding: 16 }
                    }
                }
            }
        });
    }
});
