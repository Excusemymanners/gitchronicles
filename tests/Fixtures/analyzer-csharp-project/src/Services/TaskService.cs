using TaskBoard.Models;

namespace TaskBoard.Services;

public class TaskService
{
    private readonly ITaskRepository repository;

    public TaskService(ITaskRepository repository)
    {
        this.repository = repository;
    }

    public TaskItem Create(string title)
    {
        var item = new TaskItem { Title = title };
        repository.Add(item);
        return item;
    }

    private void Forget() { }
}
