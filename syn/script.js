$(function() {
  
  const toggleButton = document.querySelector('.nav-toggle');
  const navigationPanel = document.querySelector('.nav');
  const navLinks = document.querySelectorAll('.nav_link');

  toggleButton.addEventListener('click', () => {
    // При каждом нажатии на кнопку, проверяем видимость панели
    if (navigationPanel.style.display === 'none' || navigationPanel.style.display === '') {
      // Если панель скрыта или не имеет стиля display, то отображаем её
      navigationPanel.style.display = 'flex';
      toggleButton.classList.add('active'); // Добавляем класс "active" для изменения иконки
    } else {
      // Если панель уже отображается, то скрываем её
      navigationPanel.style.display = 'none';
      toggleButton.classList.remove('active'); // Удаляем класс "active" для изменения иконки
    }
  });

  // Обработчик события для ссылок в панели навигации
  navLinks.forEach((link) => {
    link.addEventListener('click', () => {
      // При клике на ссылку скрываем панель
      navigationPanel.style.display = 'none';
    });
  });
  
  /* Colapse */
  $("[data-collapse]").on("click", function(event) {
    event.preventDefault();
    
    var $this = $(this),
        blockId = $this.data('collapse');
    
    $this.toggleClass("active");
  });

});