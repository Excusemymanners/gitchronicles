using Microsoft.AspNetCore.Mvc;
using TaskBoard.Services;

namespace TaskBoard.Controllers;

[ApiController]
[Route("api/tasks")]
public class TasksController : ControllerBase
{
    private readonly TaskService service;

    public TasksController(TaskService service) => this.service = service;

    [HttpPost]
    public IActionResult Create(string title) => Ok(service.Create(title));

    [HttpGet("{id}")]
    public IActionResult Show(int id) => Ok(id);
}
