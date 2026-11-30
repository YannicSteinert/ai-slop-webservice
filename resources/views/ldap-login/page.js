// Prevents double submits; the form still works without JavaScript.
document.querySelector('form').addEventListener('submit', function (e) {
  e.currentTarget.querySelector('button').disabled = true;
});
