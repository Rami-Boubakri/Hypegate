import { Chart, registerables } from 'chart.js';

Chart.register(...registerables);

for (const canvas of document.querySelectorAll('canvas[data-dashboard-chart]')) {
    const { type, labels, values, label, max } = JSON.parse(canvas.dataset.dashboardChart);

    new Chart(canvas, {
        type,
        data: {
            labels,
            datasets: [{
                label,
                data: values,
                backgroundColor: '#8b5cf6',
                borderColor: '#8b5cf6',
            }],
        },
        options: {
            scales: {
                y: {
                    beginAtZero: true,
                    ...(max === undefined ? {} : { suggestedMax: max }),
                },
            },
        },
    });
}