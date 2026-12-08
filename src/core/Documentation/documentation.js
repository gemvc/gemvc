/* global documentationData, escapeHtml, generateParameterTable */
function docEscapeHtml(value) {
    if (typeof escapeHtml === 'function') {
        return escapeHtml(value);
    }
    return String(value ?? '')
        .replace(/&/g, '&amp;')
        .replace(/</g, '&lt;')
        .replace(/>/g, '&gt;')
        .replace(/"/g, '&quot;')
        .replace(/'/g, '&#39;');
}

function toggleService(element) {
    const methodsContainer = element.nextElementSibling;
    const isExpanded = methodsContainer.style.display === 'block';
    const arrow = element.querySelector('svg');
    methodsContainer.style.display = isExpanded ? 'none' : 'block';
    if (arrow) {
        arrow.style.transform = isExpanded ? 'rotate(0deg)' : 'rotate(90deg)';
    }
}

function showEndpoint(serviceName, methodName) {
    const service = documentationData[serviceName];
    if (!service || !service.endpoints || !service.endpoints[methodName]) {
        document.getElementById('endpoint-content').innerHTML = '<p>Endpoint not found</p>';
        return;
    }
    const endpoint = service.endpoints[methodName];
    const rawMethod = endpoint.method ? String(endpoint.method) : 'UNKNOWN';
    const methodClass = docEscapeHtml(rawMethod.toLowerCase());
    const content = `
        <div class="endpoint-details">
            <div class="endpoint-header">
                <span class="method method-${methodClass}">${docEscapeHtml(rawMethod)}</span>
                <span class="url">${docEscapeHtml(endpoint.url || '/')}</span>
            </div>
            <div class="endpoint-description">${docEscapeHtml(endpoint.description || 'No description available')}</div>
            <div class="endpoint-example"><strong>Example:</strong> <code>${docEscapeHtml(endpoint.example || 'No example documented by developer')}</code></div>
            <div class="content-wrapper">
                <div class="main-content">
                    <div class="response-section">
                        <div class="response-code"><pre><code>${docEscapeHtml(formatJson(endpoint.response))}</code></pre></div>
                    </div>
                </div>
                <div class="parameters"><h3>Parameters</h3>${generateParameterTable(endpoint)}</div>
            </div>
        </div>`;
    document.getElementById('endpoint-content').innerHTML = content;
}

function formatJson(json) {
    if (!json) return 'No example response available';
    try {
        const parsed = typeof json === 'string' ? JSON.parse(json) : json;
        return JSON.stringify(parsed, null, 2);
    } catch (e) {
        return String(json);
    }
}

function downloadPostmanCollection() {
    try {
        const collection = {
            info: {
                name: 'API Documentation',
                _postman_id: Date.now().toString(),
                schema: 'https://schema.getpostman.com/json/collection/v2.1.0/collection.json'
            },
            item: []
        };

        Object.entries(documentationData).forEach(([endpointName, endpoint]) => {
            const folder = {
                name: endpointName,
                description: endpoint.description,
                item: []
            };

            Object.entries(endpoint.endpoints).forEach(([methodName, method]) => {
                const queryItems = [];
                if (method.urlparams && method.method === 'GET') {
                    Object.entries(method.urlparams).forEach(([key, param]) => {
                        queryItems.push({
                            key: key,
                            value: '',
                            description: 'Type: ' + param.type + (param.required ? ' (Required)' : '')
                        });
                    });
                }
                if (method.get_parameters) {
                    Object.entries(method.get_parameters).forEach(([key, param]) => {
                        queryItems.push({
                            key: key,
                            value: '',
                            description: 'Type: ' + param.type + (param.required ? ' (Required)' : '')
                        });
                    });
                }
                if (method.query_parameters) {
                    if (method.query_parameters.filters && Object.keys(method.query_parameters.filters).length > 0) {
                        queryItems.push({
                            key: 'filter_by',
                            value: '',
                            description: 'Filterable: ' + Object.keys(method.query_parameters.filters).join(', '),
                            disabled: true
                        });
                    }
                    if (method.query_parameters.search && Object.keys(method.query_parameters.search).length > 0) {
                        queryItems.push({
                            key: 'find_like',
                            value: '',
                            description: 'Searchable: ' + Object.keys(method.query_parameters.search).join(', '),
                            disabled: true
                        });
                    }
                    if (method.query_parameters.sort && Object.keys(method.query_parameters.sort).length > 0) {
                        queryItems.push({
                            key: 'sort_by',
                            value: '',
                            description: 'Sortable: ' + Object.keys(method.query_parameters.sort).join(', '),
                            disabled: true
                        });
                    }
                }

                const queryStr = queryItems.filter(q => !q.disabled).map(q => q.key + '=').join('&');
                const rawUrl = queryStr !== ''
                    ? '{{base_url}}' + method.url + (method.url.endsWith('/') ? '?' : '/?') + queryStr
                    : '{{base_url}}' + method.url;

                const request = {
                    name: methodName,
                    request: {
                        method: method.method,
                        description: method.description,
                        url: {
                            raw: rawUrl,
                            host: ['{{base_url}}'],
                            path: method.url.split('/').filter(Boolean),
                            query: queryItems
                        },
                        header: [
                            {
                                key: 'Content-Type',
                                value: 'application/json'
                            }
                        ]
                    }
                };

                if (method.urlparams && method.method !== 'GET') {
                    request.request.url.variable = [];
                    Object.entries(method.urlparams).forEach(([name, param]) => {
                        request.request.url.variable.push({
                            key: name,
                            value: '',
                            description: 'Type: ' + param.type + (param.required ? ' (Required)' : '')
                        });
                    });
                }

                if (method.parameters && Object.keys(method.parameters).length > 0) {
                    const bodySample = {};
                    Object.entries(method.parameters).forEach(([name, param]) => {
                        bodySample[name] = param.type;
                    });
                    request.request.body = {
                        mode: 'raw',
                        raw: JSON.stringify(bodySample, null, 2),
                        options: {
                            raw: {
                                language: 'json'
                            }
                        }
                    };
                }

                folder.item.push(request);
            });

            collection.item.push(folder);
        });

        const blob = new Blob([JSON.stringify(collection, null, 2)], { type: 'application/json' });
        const url = window.URL.createObjectURL(blob);
        const a = document.createElement('a');
        a.href = url;
        a.download = 'api_collection.json';
        document.body.appendChild(a);
        a.click();
        window.URL.revokeObjectURL(url);
        document.body.removeChild(a);
    } catch (error) {
        console.error('Error generating Postman collection:', error);
        alert('Error generating Postman collection. Please check the console for details.');
    }
}

function toggleMobileMenu() {
    const navTree = document.querySelector('.nav-tree');
    if (navTree) {
        navTree.classList.toggle('active');
    }
}

document.addEventListener('click', function(event) {
    const navTree = document.querySelector('.nav-tree');
    const mobileMenuToggle = document.querySelector('.mobile-menu-toggle');
    if (navTree && mobileMenuToggle && window.innerWidth <= 768 &&
        !navTree.contains(event.target) &&
        !mobileMenuToggle.contains(event.target)) {
        navTree.classList.remove('active');
    }
});

window.addEventListener('resize', function() {
    const navTree = document.querySelector('.nav-tree');
    if (navTree && window.innerWidth > 768) {
        navTree.classList.remove('active');
    }
});

document.addEventListener('DOMContentLoaded', function() {
    const firstService = document.querySelector('.service-name');
    if (firstService) {
        toggleService(firstService);
    }
});
