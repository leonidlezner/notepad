// Who is using the page: the user id (it scopes every key stored in the browser) and the CSRF token for the api.
export const userId = document.body.dataset.userId;
export const csrfToken = document.querySelector('#logout-form [name=csrf_token]').value;
